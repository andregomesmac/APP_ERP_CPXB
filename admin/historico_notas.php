<?php
// Arquivo: /admin/historico_notas.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';
require_once __DIR__ . '/cpxb_gateway.php'; // Comunicação com a API

$db = new Database();
$conn = $db->getConnection();

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing para evitar erro 1265 de ENUM truncado)
// Transforma colunas ENUM em VARCHAR para permitir novos status (devolvida, estornado)
// ==============================================================================
try { $conn->exec("ALTER TABLE notas_fiscais MODIFY COLUMN status VARCHAR(50) DEFAULT 'pendente'"); } catch (\Throwable $t) {}
try { $conn->exec("ALTER TABLE pedidos_venda MODIFY COLUMN status VARCHAR(50) DEFAULT 'orcamento'"); } catch (\Throwable $t) {}
try { $conn->exec("ALTER TABLE notas_venda MODIFY COLUMN status VARCHAR(50) DEFAULT 'finalizada_balcao'"); } catch (\Throwable $t) {}
try { $conn->exec("ALTER TABLE financeiro_contas MODIFY COLUMN status VARCHAR(50) DEFAULT 'pendente'"); } catch (\Throwable $t) {}

// ==========================================
// API REST INTERNA (AJAX) - CANCELAMENTO, REMISSÃO, DEVOLUÇÃO E FILA
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0);
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {
        // =========================================================
        // GATILHO MANUAL DE SINCRONIZAÇÃO
        // =========================================================
        if ($acao === 'sincronizar_manual') {
            try {
                $script_atualiza = __DIR__ . '/atualiza_notas.php';
                $script_monitor  = __DIR__ . '/monitor_cancelamentos.php';

                if (function_exists('exec') && is_callable('exec')) {
                    $php_bin = '/usr/local/bin/php'; 
                    if (!file_exists($php_bin)) $php_bin = PHP_BINARY; 
                    if (file_exists($script_atualiza)) exec($php_bin . ' ' . escapeshellarg($script_atualiza) . ' > /dev/null 2>&1 &');
                    if (file_exists($script_monitor)) exec($php_bin . ' ' . escapeshellarg($script_monitor) . ' > /dev/null 2>&1 &');
                } else {
                    ob_start();
                    if (file_exists($script_atualiza)) include($script_atualiza);
                    if (file_exists($script_monitor)) include($script_monitor);
                    ob_end_clean();
                }
                echo json_encode(['status' => 'success', 'message' => 'Sincronização e estornos executados com sucesso!']);
            } catch (Exception $e) {
                echo json_encode(['status' => 'error', 'message' => 'Falha na rotina: ' . $e->getMessage()]);
            }
            exit();
        }

        // =========================================================
        // 1. PREPARAR DEVOLUÇÃO (Carrega dados para a Preview)
        // =========================================================
        if ($acao === 'preparar_devolucao') {
            $nota_id = (int)($data['nota_id'] ?? 0);
            
            $stmt = $conn->prepare("SELECT * FROM notas_fiscais WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$nota_id, $sessao_empresa_id]);
            $nota = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$nota || !in_array(strtolower($nota['status']), ['autorizada', 'emitida'])) {
                throw new Exception("Apenas notas autorizadas e válidas podem ser devolvidas.");
            }

            $itens_db = [];
            if ($nota['modelo'] === '55' && !empty($nota['pedido_id'])) {
                $stmt_it = $conn->prepare("SELECT i.produto_id as id, p.codigo_barras, p.descricao, p.unidade_medida as un, i.quantidade, i.valor_unitario as preco, p.ncm, p.cfop_padrao FROM pedidos_venda_itens i INNER JOIN produtos p ON i.produto_id = p.id WHERE i.pedido_id = ?");
                $stmt_it->execute([$nota['pedido_id']]);
                $itens_db = $stmt_it->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($nota['modelo'] === '65' && !empty($nota['nota_venda_id'])) {
                $stmt_it = $conn->prepare("SELECT i.produto_id as id, p.codigo_barras, p.descricao, p.unidade_medida as un, i.quantidade, i.valor_unitario as preco, p.ncm, p.cfop_padrao FROM notas_venda_itens i INNER JOIN produtos p ON i.produto_id = p.id WHERE i.nota_venda_id = ?");
                $stmt_it->execute([$nota['nota_venda_id']]);
                $itens_db = $stmt_it->fetchAll(PDO::FETCH_ASSOC);
            }

            if (empty($itens_db)) throw new Exception("Itens da nota original não encontrados no banco de dados.");

            foreach ($itens_db as &$it) {
                $cfop_venda = substr(preg_replace('/\D/', '', $it['cfop_padrao'] ?? '5102'), 0, 4);
                $cfop_devolucao = '1202'; 
                if (strpos($cfop_venda, '6') === 0) $cfop_devolucao = '2202'; 
                if (strpos($cfop_venda, '5') === 0 && strpos($cfop_venda, '5405') !== false) $cfop_devolucao = '1411'; 
                
                $it['cfop_devolucao'] = $cfop_devolucao;
            }

            echo json_encode([
                'status' => 'success', 
                'nota_id' => $nota_id,
                'modelo' => $nota['modelo'],
                'numero' => $nota['numero'],
                'chave' => $nota['chave_acesso'],
                'itens' => $itens_db
            ]);
            exit();
        }

        // =========================================================
        // 2. TRANSMITIR DEVOLUÇÃO (Grava no banco e envia ao Gateway)
        // =========================================================
        if ($acao === 'transmitir_devolucao') {
            $nota_id = (int)($data['nota_id'] ?? 0);
            $itens_devolver = $data['itens'] ?? []; 
            
            if (empty($itens_devolver)) throw new Exception("Nenhum item selecionado para devolução.");

            $conn->beginTransaction();

            $stmt = $conn->prepare("SELECT * FROM notas_fiscais WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$nota_id, $sessao_empresa_id]);
            $nota_original = $stmt->fetch(PDO::FETCH_ASSOC);
            $chave_original = preg_replace('/\D/', '', $nota_original['chave_acesso']);

            $stmt_estoque = $conn->prepare("UPDATE produtos SET estoque_atual = estoque_atual + ? WHERE id = ? AND empresa_id = ?");
            $total_devolucao = 0;
            $payload_itens = [];

            foreach ($itens_devolver as $item) {
                $qtd = (float)$item['quantidade'];
                $preco = (float)$item['preco'];
                if ($qtd <= 0) continue; 
                
                $total_devolucao += ($qtd * $preco);
                
                $stmt_estoque->execute([$qtd, $item['id'], $sessao_empresa_id]);

                $payload_itens[] = [
                    'produto_id' => $item['id'],
                    'codigo_barras' => trim($item['codigo_barras'] ?? ''),
                    'xProd' => 'DEVOLUCAO: ' . cpxbGatewayUpper($item['descricao']), 
                    'NCM' => cpxbGatewayDigits($item['ncm'] ?? ''),
                    'CFOP' => $item['cfop_devolucao'], 
                    'uCom' => trim($item['un'] ?? 'UN') ?: 'UN',
                    'qCom' => $qtd,
                    'vUnCom' => $preco,
                ];
            }

            if (empty($payload_itens)) throw new Exception("Nenhum item com quantidade válida para devolução.");

            $cliente_id = null;
            if ($nota_original['modelo'] === '55' && !empty($nota_original['pedido_id'])) {
                $conn->prepare("UPDATE pedidos_venda SET status = 'devolvido' WHERE id = ?")->execute([$nota_original['pedido_id']]);
                $conn->prepare("UPDATE financeiro_contas SET status = 'estornado', descricao = CONCAT(LEFT(descricao, 200), ' (DEVOLUCAO)') WHERE vinculo_id = ? AND origem = 'venda_pedido'")->execute([$nota_original['pedido_id']]);
                
                $stmt_c = $conn->prepare("SELECT cliente_id FROM pedidos_venda WHERE id = ?");
                $stmt_c->execute([$nota_original['pedido_id']]);
                $cliente_id = $stmt_c->fetchColumn();
            } elseif ($nota_original['modelo'] === '65' && !empty($nota_original['nota_venda_id'])) {
                $conn->prepare("UPDATE notas_venda SET status = 'devolvida' WHERE id = ?")->execute([$nota_original['nota_venda_id']]);
                $conn->prepare("UPDATE financeiro_contas SET status = 'estornado', descricao = CONCAT(LEFT(descricao, 200), ' (DEVOLUCAO)') WHERE vinculo_id = ? AND origem = 'venda_pdv'")->execute([$nota_original['nota_venda_id']]);
                
                $stmt_c = $conn->prepare("SELECT cliente_id FROM notas_venda WHERE id = ?");
                $stmt_c->execute([$nota_original['nota_venda_id']]);
                $cliente_id = $stmt_c->fetchColumn();
            }

            $conn->prepare("UPDATE notas_fiscais SET status = 'devolvida', motivo_sefaz = 'Gerada NFe de Devolução/Entrada.' WHERE id = ?")->execute([$nota_id]);

            $stmt_f = $conn->prepare("SELECT * FROM empresas WHERE id = ?");
            $stmt_f->execute([$sessao_empresa_id]);
            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);

            if ($cliente_id) {
                $stmt_cli = $conn->prepare("SELECT * FROM clientes WHERE id = ?");
                $stmt_cli->execute([$cliente_id]);
                $cliente = $stmt_cli->fetch(PDO::FETCH_ASSOC);
                $destinatario = cpxbGatewayBuildDestinatario($cliente);
            } else {
                $destinatario = cpxbGatewayBuildDestinatario([], [
                    'documento' => $fiscal['cpf_cnpj'], 
                    'ie'        => $fiscal['rg_inscricao_estadual'],
                    'nome' => $fiscal['razao_social'], 
                    'cidade' => $fiscal['cidade'], 
                    'estado' => $fiscal['estado'],
                    'cep' => $fiscal['cep'] ?? '',
                    'rua' => $fiscal['rua'] ?? '',
                    'numero' => $fiscal['numero'] ?? '',
                    'bairro' => $fiscal['bairro'] ?? ''
                ]);
            }

            $payload_devolucao = [
                'modelo' => '55',
                'numero' => 0,
                'natureza_operacao' => 'DEVOLUCAO DE MERCADORIA',
                'tipo_nf' => 0,
                'finNFe' => 4,
                'chave_referencia' => $chave_original,
                'emitente' => ['cnpj' => cpxbGatewayDigits($fiscal['cpf_cnpj'])],
                'destinatario' => $destinatario,
                'itens' => $payload_itens,
            
                'valor_produtos' => round($total_devolucao, 2),
                'valor_total' => round($total_devolucao, 2),
            
                'pagamento' => [
                    'tPag' => '90',
                    'vPag' => '0.00'
                ]
            ];

            $gateway_result = cpxbGatewayEmitirVenda($conn, $sessao_empresa_id, $payload_devolucao);
            $gateway_data = $gateway_result['data'] ?? [];
            $queue_id_gateway = (int)($gateway_data['queue_id'] ?? 0);
            
            if ($queue_id_gateway > 0) {
                $conn->commit();
                echo json_encode([
                    'status' => 'success', 
                    'message' => 'NFe de Devolução transmitida com sucesso para a SEFAZ! O Estoque foi atualizado.', 
                    'queue_id' => $queue_id_gateway, 
                    'nota_id' => $nota_id
                ]);
                exit();
            } else {
                throw new Exception("Falha no Gateway ao gerar Devolução: " . ($gateway_data['message'] ?? 'Erro Desconhecido'));
            }
        }

        // =========================================================
        // REMITIR NOTA (Reconstrói o payload e reenvia para o Gateway)
        // =========================================================
        if ($acao === 'remitir_nota') {
            $nota_id = (int)($data['nota_id'] ?? 0);
            
            $stmt = $conn->prepare("SELECT * FROM notas_fiscais WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$nota_id, $sessao_empresa_id]);
            $nota = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$nota) throw new Exception("Nota fiscal não encontrada ou sem permissão.");

            $nova_data = date('Y-m-d H:i:s');
            
            $conn->beginTransaction();
            
            $stmt_upd = $conn->prepare("UPDATE notas_fiscais SET data_emissao = ?, status = 'processando', motivo_sefaz = 'Reenviando para a SEFAZ...' WHERE id = ?");
            $stmt_upd->execute([$nova_data, $nota_id]);

            if ($nota['modelo'] === '55' && !empty($nota['pedido_id'])) {
                $conn->prepare("UPDATE pedidos_venda SET data_emissao = ? WHERE id = ?")->execute([$nova_data, $nota['pedido_id']]);
            } elseif ($nota['modelo'] === '65' && !empty($nota['nota_venda_id'])) {
                $conn->prepare("UPDATE notas_venda SET data_emissao = ? WHERE id = ?")->execute([$nova_data, $nota['nota_venda_id']]);
            }

            $stmt_f = $conn->prepare("SELECT * FROM empresas WHERE id = ?");
            $stmt_f->execute([$sessao_empresa_id]);
            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);

            if (in_array($nota['modelo'], ['55', '65'])) {
                $cliente_id = null;
                $itens_db = [];
                $forma_pagamento_raw = 'dinheiro';

                if ($nota['modelo'] === '55') {
                    $stmt_ped = $conn->prepare("SELECT * FROM pedidos_venda WHERE id = ?");
                    $stmt_ped->execute([$nota['pedido_id']]);
                    $origem = $stmt_ped->fetch(PDO::FETCH_ASSOC);
                    $cliente_id = $origem['cliente_id'];

                    $stmt_it = $conn->prepare("SELECT i.*, p.codigo_barras, p.descricao, p.unidade_medida, p.ncm, p.cfop_padrao FROM pedidos_venda_itens i INNER JOIN produtos p ON i.produto_id = p.id WHERE i.pedido_id = ?");
                    $stmt_it->execute([$nota['pedido_id']]);
                    $itens_db = $stmt_it->fetchAll(PDO::FETCH_ASSOC);
                    
                    $forma_pagamento_raw = '15'; 
                } else {
                    $stmt_vend = $conn->prepare("SELECT * FROM notas_venda WHERE id = ?");
                    $stmt_vend->execute([$nota['nota_venda_id']]);
                    $origem = $stmt_vend->fetch(PDO::FETCH_ASSOC);
                    $cliente_id = $nota['cliente_id'] ?? $origem['cliente_id'] ?? null;
                    
                    $forma_pagamento_raw = $origem['forma_pagamento'] ?? 'dinheiro';

                    $stmt_it = $conn->prepare("SELECT i.*, p.codigo_barras, p.descricao, p.unidade_medida, p.ncm, p.cfop_padrao FROM notas_venda_itens i INNER JOIN produtos p ON i.produto_id = p.id WHERE i.nota_venda_id = ?");
                    $stmt_it->execute([$nota['nota_venda_id']]);
                    $itens_db = $stmt_it->fetchAll(PDO::FETCH_ASSOC);
                }

                if ($cliente_id) {
                    $stmt_cli = $conn->prepare("SELECT * FROM clientes WHERE id = ?");
                    $stmt_cli->execute([$cliente_id]);
                    $cliente = $stmt_cli->fetch(PDO::FETCH_ASSOC);
                    $destinatario = cpxbGatewayBuildDestinatario($cliente);
                } else {
                    $destinatario = cpxbGatewayBuildDestinatario([], [
                        'documento' => $origem['cpf_cnpj_nota'] ?? '', 
                        'nome' => 'CONSUMIDOR FINAL', 
                        'cidade' => $fiscal['cidade'], 
                        'estado' => $fiscal['estado'],
                        'cep' => $fiscal['cep'] ?? '',
                        'rua' => $fiscal['rua'] ?? '',
                        'numero' => $fiscal['numero'] ?? '',
                        'bairro' => $fiscal['bairro'] ?? ''
                    ]);
                }

                $payload_itens = [];
                foreach ($itens_db as $item) {
                    $payload_itens[] = [
                        'produto_id' => $item['produto_id'],
                        'codigo_barras' => trim($item['codigo_barras'] ?? ''),
                        'xProd' => cpxbGatewayUpper($item['descricao']),
                        'NCM' => cpxbGatewayDigits($item['ncm'] ?? ''),
                        'CFOP' => cpxbGatewayDigits($item['cfop_padrao'] ?? '5102') ?: '5102',
                        'uCom' => trim($item['unidade_medida'] ?? 'UN') ?: 'UN',
                        'qCom' => (float)$item['quantidade'],
                        'vUnCom' => (float)$item['valor_unitario'],
                    ];
                }

                $formaPgtoERP = strtolower(trim($forma_pagamento_raw));
                $tPag = '01'; 
                if ($formaPgtoERP === 'dinheiro' || $formaPgtoERP === '01') $tPag = '01';
                elseif ($formaPgtoERP === 'cheque' || $formaPgtoERP === '02') $tPag = '02';
                elseif ($formaPgtoERP === 'credito' || $formaPgtoERP === '03') $tPag = '03';
                elseif ($formaPgtoERP === 'debito' || $formaPgtoERP === '04') $tPag = '04';
                elseif ($formaPgtoERP === 'pix' || $formaPgtoERP === '17') $tPag = '17';
                elseif ($formaPgtoERP === 'boleto' || $formaPgtoERP === '15') $tPag = '15';
                else $tPag = str_pad($formaPgtoERP, 2, '0', STR_PAD_LEFT);

                $pagamento_detalhado = [
                    'tPag' => $tPag,
                    'vPag' => number_format((float)($origem['valor_total'] ?? 0), 2, '.', '')
                ];

                if (in_array($tPag, ['03', '04', '10', '17'])) {
                    $pagamento_detalhado['tpIntegra'] = 2; 
                    $pagamento_detalhado['card'] = [ 'tpIntegra' => 2 ];
                }

                $payload = [
                    'modelo' => $nota['modelo'],
                    'numero' => $nota['numero'],
                    'natureza_operacao' => $nota['natureza_operacao'] ?: ($nota['modelo'] == '65' ? 'VENDA AO CONSUMIDOR' : 'VENDA DE MERCADORIA'),
                    'emitente' => ['cnpj' => cpxbGatewayDigits($fiscal['cpf_cnpj'])],
                    'destinatario' => $destinatario,
                    'itens' => $payload_itens,
                    'pagamento' => $pagamento_detalhado
                ];

                $gateway_result = cpxbGatewayEmitirVenda($conn, $sessao_empresa_id, $payload);
                $gateway_data = $gateway_result['data'] ?? [];
                
                $queue_id_gateway = (int)($gateway_data['queue_id'] ?? 0);
                $gateway_nfe_id = (int)($gateway_data['nfe_id'] ?? 0);
                $gateway_message = trim((string)($gateway_data['message'] ?? 'Reenviado ao CPXB Gateway.'));

                if ($queue_id_gateway > 0) {
                    $sql_update = "UPDATE notas_fiscais SET gateway_queue_id = ?, gateway_nfe_id = ?, gateway_status = 'pendente', motivo_sefaz = ?, chave_acesso = NULL, xml_path = NULL, danfe_path = NULL WHERE id = ?";
                    $conn->prepare($sql_update)->execute([$queue_id_gateway, ($gateway_nfe_id > 0 ? $gateway_nfe_id : null), $gateway_message, $nota_id]);
                    
                    $conn->commit();
                    echo json_encode([
                        'status' => 'success', 
                        'message' => 'Nota reenviada ao Gateway com a data de hoje!', 
                        'queue_id' => $queue_id_gateway, 
                        'nota_id' => $nota_id
                    ]);
                    exit();
                } else {
                    throw new Exception("Gateway retornou erro: " . $gateway_message);
                }
            } else {
                throw new Exception("A reemissão automática via histórico não suporta NFS-e. Reemita pela origem.");
            }
        }

        // =========================================================
        // SOLICITA O CANCELAMENTO NO GATEWAY
        // =========================================================
        if ($acao === 'cancelar_nota') {
            $nota_id = (int)($data['nota_id'] ?? 0);
            $motivo = trim($data['motivo'] ?? '');

            if ($nota_id <= 0) throw new Exception("Nota fiscal não informada.");
            if (strlen($motivo) < 15) throw new Exception("A SEFAZ exige que o motivo do cancelamento tenha pelo menos 15 caracteres.");

            $stmt = $conn->prepare("SELECT * FROM notas_fiscais WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$nota_id, $sessao_empresa_id]);
            $nota = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$nota) throw new Exception("Nota fiscal não encontrada ou sem permissão.");

            $auth = cpxbGatewayAuthenticate($conn, $sessao_empresa_id); 
            $token = $auth['token'] ?? '';
            $base_url = rtrim($auth['base_url'] ?? '', '/');
            
            if (!$token) throw new Exception('Falha ao obter o token de autenticação do Gateway.');

            $chave_limpa = preg_replace('/\D/', '', $nota['chave_acesso'] ?? '');

            if (in_array($nota['modelo'], ['55', '65'])) {
                $url = $base_url . '/public/index.php?uri=cancelar-nfe';
                $payload = [
                    'motivo' => $motivo, 
                    'codigo_cancelamento' => '1', 
                    'modelo' => $nota['modelo']
                ];
                
                if (!empty($nota['gateway_nfe_id'])) {
                    $payload['nfe_id'] = $nota['gateway_nfe_id'];
                }
                if (!empty($chave_limpa)) {
                    $payload['chave_acesso'] = $chave_limpa;
                } else {
                    $payload['numero_nf'] = $nota['numero'];
                }
            } else {
                if (empty($chave_limpa)) throw new Exception("A chave de acesso é obrigatória para o cancelamento da NFS-e.");
                $url = $base_url . '/public/index.php?uri=cancelar-nfse';
                $payload = ['chaveAcesso' => $chave_limpa, 'cMotivo' => '1', 'xMotivo' => $motivo];
            }

            $response = cpxbGatewayRequest('POST', $url, $payload, $token);

            if (!isset($response['success']) || !$response['success']) {
                throw new Exception($response['message'] ?? "A SEFAZ recusou a solicitação. Verifique o motivo.");
            }

            $queue_id = $response['data']['queue_id'] ?? null;
            
            if ($queue_id) {
                $stmt_update = $conn->prepare("UPDATE notas_fiscais SET status = 'cancelamento_pendente', gateway_queue_id = ?, gateway_status = 'pendente', motivo_sefaz = ? WHERE id = ?");
                $stmt_update->execute([$queue_id, "Cancelamento solicitado. Aguardando SEFAZ...", $nota_id]);
                echo json_encode(['status' => 'success', 'queue_id' => $queue_id, 'nota_id' => $nota_id]);
            } else {
                $stmt_update = $conn->prepare("UPDATE notas_fiscais SET status = 'cancelada', motivo_sefaz = ? WHERE id = ?");
                $stmt_update->execute(["Cancelada via API: " . $motivo, $nota_id]);
                
                $stmt_get = $conn->prepare("SELECT numero, empresa_id, nota_venda_id FROM notas_fiscais WHERE id = ?");
                $stmt_get->execute([$nota_id]);
                $nota_get = $stmt_get->fetch(PDO::FETCH_ASSOC);
                
                if ($nota_get) {
                    if (!empty($nota_get['nota_venda_id'])) {
                        try { $conn->prepare("UPDATE notas_venda SET status = 'cancelada' WHERE id = ?")->execute([$nota_get['nota_venda_id']]); } catch (\Throwable $t) {}
                    }
                    try { $conn->prepare("UPDATE notas_servico SET status = 'cancelada' WHERE numero_nota = ? AND empresa_id = ?")->execute([$nota_get['numero'], $nota_get['empresa_id']]); } catch (\Throwable $t) {}
                    try { $conn->prepare("UPDATE financeiro_contas SET status = 'cancelado', descricao = CONCAT('[CANCELADA] ', LEFT(descricao, 200)) WHERE origem = 'nfse_servico' AND vinculo_id = (SELECT id FROM notas_servico WHERE numero_nota = ? AND empresa_id = ?)")->execute([$nota_get['numero'], $nota_get['empresa_id']]); } catch (\Throwable $t) {}
                }
                echo json_encode(['status' => 'success_instant', 'message' => 'Nota cancelada com sucesso.']);
            }
            exit();
        }

        // =========================================================
        // CONSULTA A FILA DO GATEWAY (POLLING CORRIGIDO)
        // =========================================================
        if ($acao === 'consultar_fila_gateway') {
            $queue_id = (int)($data['queue_id'] ?? 0);
            $nota_id = (int)($data['nota_id'] ?? 0);
            $tipo_acao = $data['tipo_acao'] ?? ''; // Pode vir 'devolucao', 'remissao' ou 'cancelamento'
            
            $auth = cpxbGatewayAuthenticate($conn, $sessao_empresa_id); 
            $token = $auth['token'] ?? '';
            $base_url = rtrim($auth['base_url'] ?? '', '/');
            
            $url = $base_url . '/public/index.php?uri=consultar-fila&id=' . $queue_id;
            $response = cpxbGatewayRequest('GET', $url, [], $token);
            
            if (isset($response['success']) && $response['success'] && isset($response['data']['status'])) {
                $status_fila = $response['data']['status'];
                
                if ($status_fila === 'concluido') {
                    if ($tipo_acao === 'remissao') {
                        $stmt_update = $conn->prepare("UPDATE notas_fiscais SET status = 'autorizada', motivo_sefaz = 'Reemitida com Sucesso.' WHERE id = ?");
                        $stmt_update->execute([$nota_id]);
                        
                        $script_atualiza = __DIR__ . '/atualiza_notas.php';
                        if (function_exists('exec') && is_callable('exec') && file_exists($script_atualiza)) {
                            $php_bin = '/usr/local/bin/php'; 
                            if (!file_exists($php_bin)) $php_bin = PHP_BINARY; 
                            exec($php_bin . ' ' . escapeshellarg($script_atualiza) . ' > /dev/null 2>&1 &');
                        }
                    } elseif ($tipo_acao === 'devolucao') {
                        // CRÍTICO: Mantém a nota original como devolvida e não a sobrescreve como 'autorizada'
                        $stmt_update = $conn->prepare("UPDATE notas_fiscais SET status = 'devolvida', motivo_sefaz = 'Devolução Autorizada na SEFAZ.' WHERE id = ?");
                        $stmt_update->execute([$nota_id]);
                        
                        // Chama o webhook para que o ERP possa importar a NOVA nota de entrada gerada pelo Gateway
                        $script_atualiza = __DIR__ . '/atualiza_notas.php';
                        if (function_exists('exec') && is_callable('exec') && file_exists($script_atualiza)) {
                            $php_bin = '/usr/local/bin/php'; 
                            if (!file_exists($php_bin)) $php_bin = PHP_BINARY; 
                            exec($php_bin . ' ' . escapeshellarg($script_atualiza) . ' > /dev/null 2>&1 &');
                        }
                    } else { // Cancelamento
                        $stmt_update = $conn->prepare("UPDATE notas_fiscais SET status = 'cancelada', motivo_sefaz = 'Cancelada com Sucesso na SEFAZ' WHERE id = ?");
                        $stmt_update->execute([$nota_id]);
                        // O status financeiro já foi cancelado na chamada original (acao=cancelar_nota)
                    }

                } elseif ($status_fila === 'erro' || $status_fila === 'rejeitada') {
                    $erro_api = $response['data']['ultimo_erro'] ?? 'Rejeitado pela SEFAZ.';
                    
                    if ($tipo_acao === 'remissao') {
                        $conn->prepare("UPDATE notas_fiscais SET status = 'rejeitada', motivo_sefaz = ? WHERE id = ?")->execute(["Erro Remissão: " . $erro_api, $nota_id]);
                    } elseif ($tipo_acao === 'devolucao') {
                        $conn->prepare("UPDATE notas_fiscais SET status = 'autorizada', motivo_sefaz = ? WHERE id = ?")->execute(["Falha na Devolução: " . $erro_api, $nota_id]);
                    } else {
                        $conn->prepare("UPDATE notas_fiscais SET status = 'autorizada', motivo_sefaz = ? WHERE id = ?")->execute(["Erro Cancelamento: " . $erro_api, $nota_id]);
                    }
                }
            }
            
            echo json_encode($response);
            exit();
        }

    } catch (Throwable $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit();
    }
}

// ==========================================
// FILTROS E VIEW
// ==========================================
$filtro_busca = $_GET['busca'] ?? '';
$filtro_data_inicio = $_GET['data_inicio'] ?? '';
$filtro_data_fim = $_GET['data_fim'] ?? '';

try {
    $sql = "SELECT id, numero, modelo, status, data_emissao, valor_total, xml_path, danfe_path, chave_acesso, motivo_sefaz, pedido_id, nota_venda_id 
            FROM notas_fiscais WHERE empresa_id = ?";
    $params = [$sessao_empresa_id];

    if (!empty($filtro_busca)) {
        $sql .= " AND (chave_acesso LIKE ? OR numero = ?)";
        $params[] = "%" . trim($filtro_busca) . "%";
        $params[] = (int)trim($filtro_busca);
    }
    if (!empty($filtro_data_inicio)) {
        $sql .= " AND DATE(data_emissao) >= ?";
        $params[] = $filtro_data_inicio;
    }
    if (!empty($filtro_data_fim)) {
        $sql .= " AND DATE(data_emissao) <= ?";
        $params[] = $filtro_data_fim;
    }
    $sql .= " ORDER BY id DESC";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $lista_notas = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $lista_notas = [];
    $erro_banco = "Erro ao carregar o histórico: " . $e->getMessage();
}

function getTipoNotaLabel($modelo) {
    if ($modelo === '55') return 'NF-e';
    if ($modelo === '65') return 'NFC-e';
    if (in_array($modelo, ['SE', 'NFS'])) return 'NFS-e';
    return 'Outro';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Histórico de Notas | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }
        html, body { max-width: 100vw; overflow-x: hidden; }
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; margin: 0; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }
        .content-wrapper { width: 95%; max-width: 1600px; margin: 0 auto; padding-top: 15px; padding-bottom: 40px; }
        
        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px;}
        .page-header-text { flex: 1; }
        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 25px; border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }
        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }
        .filter-grid { display: grid; grid-template-columns: 2fr 1fr 1fr auto auto; gap: 10px; align-items: end; margin-bottom: 20px; background: var(--bg-light, #f4f6f8); padding: 15px; border-radius: 6px; border: 1px solid #e0e0e0; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { font-size: 0.8rem; font-weight: bold; color: #555; margin-bottom: 5px; }
        .form-control { padding: 8px 12px; border: 1px solid #ccc; border-radius: 4px; font-size: 0.9rem; width: 100%; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; }
        
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 9px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 0.85rem; text-transform: uppercase; transition: 0.3s; height: 35px; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        
        .btn-sync { background: var(--success-color, #2e7d32); height: 42px; font-size: 0.95rem; display: flex; align-items: center; gap: 8px; box-shadow: 0 4px 8px rgba(46, 125, 50, 0.2); }
        .btn-sync:hover { background: #1b5e20; transform: translateY(-2px); }

        .btn-clear { background: #9e9e9e; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; color: #fff; padding: 0 15px; border-radius: 4px; font-weight: bold; font-size: 0.85rem; text-transform: uppercase; transition: 0.3s; height: 35px; cursor: pointer; border: none; }
        .btn-clear:hover { background: #757575; }
        
        .badge { padding: 5px 10px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; color: #fff; }
        .badge-tipo { background: #455a64; white-space: nowrap; display: inline-block; } 
        
        .btn-actions-group { display: flex; gap: 5px; justify-content: center; }
        .btn-edit { display: inline-block; color: #fff; padding: 6px 10px; border-radius: 4px; text-decoration: none; font-size: 0.75rem; font-weight: bold; transition: 0.3s; cursor: pointer; border: none; }
        .btn-pdf { background: #1565c0; }
        .btn-pdf:hover { background: #0d47a1; }
        .btn-xml { background: #d81b60; }
        .btn-xml:hover { background: #ad1457; }
        .btn-cancel { background: #d32f2f; }
        .btn-cancel:hover { background: #b71c1c; }
        .btn-remitir { background: #f57c00; }
        .btn-remitir:hover { background: #e65100; }
        .btn-devolver { background: #8e24aa; }
        .btn-devolver:hover { background: #6a1b9a; }
        .btn-disabled { background: #e0e0e0 !important; color: #9e9e9e !important; cursor: not-allowed; }
        
        /* Modificações para o Scroll de 400px na tabela */
        .table-responsive { 
            width: 100%; 
            max-height: 400px; /* Limite de altura definido */
            overflow-y: auto;  /* Adiciona scroll vertical */
            overflow-x: auto; 
            background: #fff; 
            border: 1px solid var(--border-color, #eee); 
            border-radius: 6px; 
        }
        .data-table { width: 100%; min-width: 1000px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 10px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; font-size: 0.9rem; vertical-align: middle; }
        
        /* Cabeçalho fixo no scroll */
        .data-table th { 
            position: sticky; 
            top: 0; 
            z-index: 10; 
            background: var(--bg-light, #f4f6f8); 
            color: #333; 
            font-weight: bold; 
            text-transform: uppercase; 
            font-size: 0.8rem; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.05); /* Sombra para separar o cabeçalho do conteúdo rolando */
        }
        .data-table tr:hover td { background: #fdfdfd; }
        
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; backdrop-filter: blur(4px); }
        .modal-content { background: #fff; padding: 25px; border-radius: 8px; width: 500px; max-width: 95vw; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        .modal-status-fila { width: 450px; text-align: center; border-top-color: var(--cpxb-blue, #1565c0); }
        
        .spinner { width: 45px; height: 45px; border: 5px solid #f3f3f3; border-top: 5px solid var(--cpxb-blue, #1565c0); border-radius: 50%; animation: spin 1s linear infinite; margin: 0 auto 15px; }
        .spin-icon { animation: spin 1s linear infinite; display: inline-block; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        
        @media (max-width: 900px) {
            .filter-grid { grid-template-columns: 1fr 1fr; }
            .filter-grid .filter-full { grid-column: 1 / -1; }
        }
        @media (max-width: 768px) {
            .content-wrapper { width: 95%; padding-top: 10px; }
            .form-panel { padding: 15px; }
            .filter-grid { grid-template-columns: 1fr; }
            .page-header { flex-direction: column; align-items: stretch; text-align: center; }
            .btn-sync { width: 100%; justify-content: center; }
        }
    </style>
</head>
<body>
    
    <div id="modal-alerta" class="modal-overlay" style="z-index: 11000;">
        <div class="modal-content" id="alerta-box" style="width: 400px; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px;">
            <div id="alerta-icon" style="font-size: 3.5rem; line-height: 1;">ℹ️</div>
            <h3 id="alerta-title" style="font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase;">Atenção</h3>
            <p id="alerta-msg" style="font-size: 1rem; color: #546e7a; margin-bottom: 10px;">Mensagem</p>
            <button class="btn-action" id="btn-alerta-ok" onclick="document.getElementById('modal-alerta').style.display='none'" style="width: 100%;">OK [ENTER]</button>
        </div>
    </div>

    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash" onerror="this.style.display='none'">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>
        
        <main class="content">
            <div class="content-wrapper">
                
                <div class="page-header">
                    <div class="page-header-text">
                        <h2>Histórico Geral de Notas</h2>
                        <p>Acompanhe, baixe XML/PDF, cancele ou reemita notas rejeitadas.</p>
                    </div>
                    <button class="btn-action btn-sync" id="btnSincronizar" onclick="sincronizarManual()">
                        <span id="icone-sync">🔄</span> SINCRONIZAR RETORNOS E ESTORNOS
                    </button>
                </div>
                
                <?php if (isset($erro_banco)): ?>
                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">
                        <?php echo htmlspecialchars($erro_banco ?? ''); ?>
                    </div>
                <?php endif; ?>

                <div class="form-panel" style="display: block;">
                    <div class="section-title" style="margin-top:0;">Filtros e Pesquisa</div>
                    
                    <form method="GET" action="historico_notas.php">
                        <div class="filter-grid">
                            <div class="filter-group filter-full">
                                <label>Pesquisar por Chave ou Nº NF</label>
                                <input type="text" name="busca" class="form-control" placeholder="Ex: 322604..." value="<?php echo htmlspecialchars($filtro_busca); ?>">
                            </div>
                            <div class="filter-group">
                                <label>Data Início</label>
                                <input type="date" name="data_inicio" class="form-control" value="<?php echo htmlspecialchars($filtro_data_inicio); ?>">
                            </div>
                            <div class="filter-group">
                                <label>Data Fim</label>
                                <input type="date" name="data_fim" class="form-control" value="<?php echo htmlspecialchars($filtro_data_fim); ?>">
                            </div>
                            <div class="filter-group">
                                <button type="submit" class="btn-action">FILTRAR</button>
                            </div>
                            <div class="filter-group">
                                <a href="historico_notas.php" class="btn-clear" style="line-height: 35px;">LIMPAR</a>
                            </div>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 80px;">Nº Nota</th>
                                    <th style="width: 80px; text-align: center;">Tipo</th>
                                    <th style="width: 140px;">Data / Hora</th>
                                    <th>Chave de Acesso</th>
                                    <th style="text-align: right; width: 110px;">Valor R$</th>
                                    <th style="text-align: center; width: 150px;">Status</th>
                                    <th style="text-align: center; width: 180px;">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($lista_notas) > 0): ?>
                                    <?php foreach ($lista_notas as $nf): 
                                        $bg_status = '#f57c00'; // Laranja
                                        $status_bd = strtolower($nf['status']);
                                        $status_text = strtoupper(str_replace('_', ' ', $status_bd));
                                        
                                        if (in_array($status_bd, ['autorizada', 'emitida'])) {
                                            $bg_status = '#2e7d32'; // Verde
                                        } elseif (in_array($status_bd, ['rejeitada', 'erro'])) {
                                            $bg_status = '#d81b60'; // Rosa
                                        } elseif (strpos($status_bd, 'cancel') !== false) {
                                            $bg_status = '#455a64'; // Cinza
                                        } elseif ($status_bd === 'processando') {
                                            $bg_status = '#1565c0'; // Azul
                                        } elseif ($status_bd === 'devolvida') {
                                            $bg_status = '#8e24aa'; // Roxo
                                        }

                                        $data_emissao_ts = strtotime($nf['data_emissao']);
                                        $agora = time();
                                        $minutos_passados = floor(($agora - $data_emissao_ts) / 60);

                                        $pode_cancelar = false;
                                        $pode_remitir = false;
                                        $pode_devolver = false;
                                        $msg_bloqueio = "Status não permite alteração.";

                                        if (in_array($status_bd, ['autorizada', 'emitida'])) {
                                            if ($nf['modelo'] == '65') {
                                                if ($minutos_passados <= 30) $pode_cancelar = true;
                                                else { $msg_bloqueio = "Prazo de 30 min expirado (NFC-e)."; $pode_devolver = true; }
                                            } elseif ($nf['modelo'] == '55') {
                                                if ($minutos_passados <= 1440) $pode_cancelar = true;
                                                else { $msg_bloqueio = "Prazo de 24h expirado (NF-e)."; $pode_devolver = true; }
                                            } elseif (in_array($nf['modelo'], ['SE', 'NFS'])) {
                                                if ($minutos_passados <= 4320) $pode_cancelar = true;
                                                else { $msg_bloqueio = "Prazo de 3 dias expirado (NFS-e)."; $pode_devolver = false; }
                                            }
                                        } 
                                        elseif (in_array($status_bd, ['rejeitada', 'erro', 'digitacao', 'assinada'])) {
                                            $pode_remitir = true;
                                        } 
                                        elseif (strpos($status_bd, 'cancel') !== false || $status_bd === 'devolvida') {
                                            $msg_bloqueio = "Nota já encontra-se anulada/morta.";
                                        } elseif ($status_bd === 'processando') {
                                            $msg_bloqueio = "Aguarde o processamento da SEFAZ.";
                                        }
                                    ?>
                                    <tr>
                                        <td><strong>#<?php echo str_pad($nf['numero'], 5, '0', STR_PAD_LEFT); ?></strong></td>
                                        <td style="text-align: center;">
                                            <span class="badge badge-tipo"><?php echo getTipoNotaLabel($nf['modelo']); ?></span>
                                        </td>
                                        <td style="color: #555;"><?php echo date('d/m/Y H:i', strtotime($nf['data_emissao'])); ?></td>
                                        <td style="font-family:monospace; font-size:0.85rem; color: #555;">
                                            <?php echo htmlspecialchars($nf['chave_acesso'] ?? '---'); ?>
                                        </td>
                                        <td style="font-weight:bold; color:var(--cpxb-blue, #1565c0); text-align: right;">
                                            R$ <?php echo number_format($nf['valor_total'], 2, ',', '.'); ?>
                                        </td>
                                        <td style="text-align: center;">
                                            <span class="badge" style="background:<?php echo $bg_status; ?>;" title="<?php echo htmlspecialchars($nf['motivo_sefaz'] ?? ''); ?>"><?php echo $status_text; ?></span>
                                        </td>
                                        
                                        <td style="text-align:center;">
                                            <div class="btn-actions-group">
                                                <?php if (!empty($nf['danfe_path'])): ?>
                                                    <a href="download_nota.php?tipo=pdf&id=<?php echo $nf['id']; ?>" target="_blank" class="btn-edit btn-pdf" title="Baixar PDF">PDF</a>
                                                <?php else: ?>
                                                    <button class="btn-edit btn-disabled" disabled title="PDF indisponível">PDF</button>
                                                <?php endif; ?>

                                                <?php if (!empty($nf['xml_path'])): ?>
                                                    <a href="download_nota.php?tipo=xml&id=<?php echo $nf['id']; ?>" class="btn-edit btn-xml" title="Baixar XML">XML</a>
                                                <?php else: ?>
                                                    <button class="btn-edit btn-disabled" disabled title="XML indisponível">XML</button>
                                                <?php endif; ?>

                                                <?php if ($pode_remitir): ?>
                                                    <button class="btn-edit btn-remitir" onclick="abrirModalRemitir(<?php echo $nf['id']; ?>, '<?php echo getTipoNotaLabel($nf['modelo']); ?>', '<?php echo $nf['numero']; ?>')" title="Reemitir a nota para a SEFAZ">REMITIR</button>
                                                <?php elseif ($pode_cancelar): ?>
                                                    <button class="btn-edit btn-cancel" onclick="abrirModalCancelar(<?php echo $nf['id']; ?>, '<?php echo getTipoNotaLabel($nf['modelo']); ?>', '<?php echo $nf['numero']; ?>')" title="Cancelar Nota Autorizada">CANC</button>
                                                <?php elseif ($pode_devolver): ?>
                                                    <button class="btn-edit btn-devolver" onclick="abrirModalDevolver(<?php echo $nf['id']; ?>, '<?php echo getTipoNotaLabel($nf['modelo']); ?>', '<?php echo $nf['numero']; ?>')" title="Devolver Mercadoria ao Estoque">DEVOLVER</button>
                                                <?php else: ?>
                                                    <button class="btn-edit btn-disabled" disabled title="<?php echo $msg_bloqueio; ?>">CANC</button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="7" style="text-align:center; padding: 40px 10px; color:#999; font-weight: bold;">Nenhuma nota fiscal encontrada com os filtros atuais.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </main>
    </div>

    <div id="modalDevolverPreview" class="modal-overlay">
        <div class="modal-content" style="width: 800px; border-top-color: #8e24aa;">
            <h3 style="color: #8e24aa; margin-top: 0; text-transform: uppercase;">NF-e de Devolução (Entrada)</h3>
            <p style="color: #555; margin-bottom: 15px; font-size: 0.95rem;">
                A nota original será marcada como devolvida. Ajuste as quantidades caso o cliente não tenha devolvido todos os itens.
            </p>
            
            <input type="hidden" id="dev_nota_id" value="">

            <div class="table-responsive" style="max-height: 300px; overflow-y: auto; margin-bottom: 15px;">
                <table class="data-table" id="tabelaDevolucao">
                    <thead style="position: sticky; top: 0; background: #f4f6f8; z-index: 10;">
                        <tr>
                            <th>Produto</th>
                            <th style="width: 80px; text-align: center;">CFOP</th>
                            <th style="width: 100px; text-align: center;">Vl. Unit (R$)</th>
                            <th style="width: 120px; text-align: center;">Qtd. Devolver</th>
                        </tr>
                    </thead>
                    <tbody>
                        </tbody>
                </table>
            </div>

            <div style="display: flex; gap: 10px; margin-top: 20px;">
                <button class="btn-clear" style="width: 40%;" onclick="fecharModalDevolverPreview()">CANCELAR</button>
                <button class="btn-action" id="btnTransmitirDevolucao" style="width: 60%; background: #8e24aa;" onclick="transmitirDevolucao()">TRANSMITIR PARA A SEFAZ</button>
            </div>
        </div>
    </div>

    <div id="modalCancelar" class="modal-overlay">
        <div class="modal-content">
            <h3 style="color: var(--cpxb-pink, #d81b60); margin-top: 0; text-transform: uppercase;">Cancelar Documento Fiscal</h3>
            <p id="cancelarText" style="color: #555; margin-bottom: 15px; font-size: 0.9rem;"></p>
            
            <input type="hidden" id="cancelar_nota_id" value="">

            <div class="form-group" style="display: flex; flex-direction: column;">
                <label style="color: var(--cpxb-blue, #1565c0); font-weight: bold; margin-bottom: 5px;">Motivo do Cancelamento (Mín. 15 caracteres) *</label>
                <textarea id="motivo_cancelamento" class="form-control" rows="4" placeholder="Ex: Erro na digitação dos valores do produto durante a venda..."></textarea>
            </div>

            <div style="display: flex; gap: 10px; margin-top: 20px;">
                <button class="btn-clear" style="width: 50%;" onclick="fecharModalCancelar()">VOLTAR</button>
                <button class="btn-action" id="btnConfirmarCancelamento" style="width: 50%; background: var(--cpxb-pink, #d81b60);" onclick="confirmarCancelamento()">CONFIRMAR</button>
            </div>
        </div>
    </div>

    <div id="modalRemitir" class="modal-overlay">
        <div class="modal-content" style="border-top-color: #f57c00;">
            <h3 style="color: #f57c00; margin-top: 0; text-transform: uppercase;">Reemitir Documento Fiscal</h3>
            <p id="remitirText" style="color: #555; margin-bottom: 15px; font-size: 0.95rem;"></p>
            
            <input type="hidden" id="remitir_nota_id" value="">

            <div style="display: flex; gap: 10px; margin-top: 20px;">
                <button class="btn-clear" style="width: 50%;" onclick="fecharModalRemitir()">VOLTAR</button>
                <button class="btn-action" id="btnConfirmarRemissao" style="width: 50%; background: #f57c00;" onclick="confirmarRemissao()">REMITIR AGORA</button>
            </div>
        </div>
    </div>

    <div id="modalStatusFila" class="modal-overlay">
        <div class="modal-content modal-status-fila">
            <div id="statusIcon">
                <div class="spinner"></div>
            </div>
            <div id="statusMessage" style="margin-bottom: 25px;">
                <h3 id="fila-titulo" style="color:var(--cpxb-blue, #1565c0); margin-bottom: 5px;">Processando...</h3>
                <p style="color: var(--text-muted);">Aguardando resposta do servidor da SEFAZ...</p>
            </div>
            <div id="statusAcoes" style="display: flex; flex-direction: column; gap: 10px;">
            </div>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let filaInterval = null;
        let currentQueueId = null;
        let currentNotaId = null;

        // ==========================================
        // ALERTA CUSTOMIZADO
        // ==========================================
        function mostrarModalAlerta(titulo, mensagem, tipo = 'info') {
            const iconEl = document.getElementById('alerta-icon');
            const boxEl = document.getElementById('alerta-box');
            const btnEl = document.getElementById('btn-alerta-ok');

            if (tipo === 'success') {
                iconEl.innerHTML = '✅';
                boxEl.style.borderTop = '6px solid var(--success-color, #2e7d32)';
                btnEl.style.background = 'var(--success-color, #2e7d32)';
            } else if (tipo === 'error') {
                iconEl.innerHTML = '❌';
                boxEl.style.borderTop = '6px solid var(--cpxb-pink, #d81b60)';
                btnEl.style.background = 'var(--cpxb-pink, #d81b60)';
            } else {
                iconEl.innerHTML = '⚠️';
                boxEl.style.borderTop = '6px solid #f9a825';
                btnEl.style.background = '#f9a825';
            }

            document.getElementById('alerta-title').innerText = titulo;
            document.getElementById('alerta-msg').innerText = mensagem;
            document.getElementById('modal-alerta').style.display = 'flex';

            setTimeout(() => btnEl.focus(), 50);
        }

        document.addEventListener('keydown', function(e) {
            if (document.getElementById('modal-alerta').style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    document.getElementById('modal-alerta').style.display = 'none';
                }
            }
        });

        // ==========================================
        // GATILHO MANUAL DE SINCRONIZAÇÃO
        // ==========================================
        async function sincronizarManual() {
            const btn = document.getElementById('btnSincronizar');
            btn.disabled = true;
            btn.innerHTML = `<span id="icone-sync" class="spin-icon">🔄</span> PROCESSANDO...`;

            try {
                const response = await fetch('historico_notas.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ acao: 'sincronizar_manual' })
                });

                const data = await response.json();

                if (data.status === 'success') {
                    mostrarModalAlerta('Sincronização Concluída', data.message, 'success');
                    setTimeout(() => window.location.reload(), 2000);
                } else {
                    mostrarModalAlerta('Erro', data.message, 'error');
                    btn.disabled = false;
                    btn.innerHTML = `<span id="icone-sync">🔄</span> SINCRONIZAR RETORNOS E ESTORNOS`;
                }
            } catch (error) {
                mostrarModalAlerta('Erro de Rede', 'Falha ao executar sincronização.', 'error');
                btn.disabled = false;
                btn.innerHTML = `<span id="icone-sync">🔄</span> SINCRONIZAR RETORNOS E ESTORNOS`;
            }
        }

        // ==========================================
        // FLUXO DE DEVOLUÇÃO COM PREVIEW E EDIÇÃO
        // ==========================================
        let itensParaDevolucao = [];

        async function abrirModalDevolver(id, tipo, numero) {
            const btn = event.currentTarget;
            const textoOriginal = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '...';

            try {
                const response = await fetch('historico_notas.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ acao: 'preparar_devolucao', nota_id: id })
                });
                const data = await response.json();

                if (data.status === 'success') {
                    document.getElementById('dev_nota_id').value = data.nota_id;
                    itensParaDevolucao = data.itens;
                    
                    const tbody = document.querySelector('#tabelaDevolucao tbody');
                    tbody.innerHTML = '';

                    itensParaDevolucao.forEach((item, index) => {
                        tbody.innerHTML += `
                            <tr>
                                <td style="font-size: 0.85rem; font-weight: bold;">${item.descricao}</td>
                                <td style="text-align: center;"><span class="badge" style="background:#8e24aa;">${item.cfop_devolucao}</span></td>
                                <td style="text-align: center;">
                                    <input type="number" class="form-control" style="padding: 5px; text-align:center;" value="${parseFloat(item.preco).toFixed(2)}" disabled>
                                </td>
                                <td style="text-align: center;">
                                    <input type="number" id="dev_qtd_${index}" class="form-control" style="padding: 5px; text-align:center; border: 2px solid #8e24aa;" value="${parseFloat(item.quantidade)}" min="0" max="${parseFloat(item.quantidade)}" step="0.001">
                                </td>
                            </tr>
                        `;
                    });
                    document.getElementById('modalDevolverPreview').style.display = 'flex';
                } else {
                    mostrarModalAlerta('Atenção', data.message, 'error');
                }
            } catch (error) {
                mostrarModalAlerta('Erro', 'Falha ao carregar itens da nota.', 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = textoOriginal;
            }
        }

        function fecharModalDevolverPreview() {
            document.getElementById('modalDevolverPreview').style.display = 'none';
        }

        async function transmitirDevolucao() {
            const btn = document.getElementById('btnTransmitirDevolucao');
            const notaId = document.getElementById('dev_nota_id').value;

            let qtdValida = false;
            itensParaDevolucao.forEach((item, index) => {
                const inputQtd = document.getElementById(`dev_qtd_${index}`);
                item.quantidade = parseFloat(inputQtd.value) || 0;
                if (item.quantidade > 0) qtdValida = true;
            });

            if (!qtdValida) {
                mostrarModalAlerta('Atenção', 'Informe uma quantidade maior que zero em pelo menos um produto para devolução.', 'warning');
                return;
            }

            btn.disabled = true;
            btn.innerText = "TRANSMITINDO...";

            try {
                const response = await fetch('historico_notas.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ acao: 'transmitir_devolucao', nota_id: notaId, itens: itensParaDevolucao })
                });
                const data = await response.json();

                if (data.status === 'success') {
                    fecharModalDevolverPreview();
                    mostrarModalAlerta('Devolução Iniciada', data.message, 'success');
                    
                    iniciarPollingFila(data.queue_id, data.nota_id, 'devolucao');
                } else {
                    mostrarModalAlerta('Falha', data.message, 'error');
                    btn.disabled = false;
                    btn.innerText = "TRANSMITIR PARA A SEFAZ";
                }
            } catch (error) {
                mostrarModalAlerta('Erro Crítico', 'Falha ao comunicar com o servidor.', 'error');
                btn.disabled = false;
                btn.innerText = "TRANSMITIR PARA A SEFAZ";
            }
        }

        // ==========================================
        // REMISSÃO DE NOTA (Reconstrução Automática)
        // ==========================================
        function abrirModalRemitir(id, tipo, numero) {
            document.getElementById('remitir_nota_id').value = id;
            document.getElementById('remitirText').innerHTML = `O documento <strong>${tipo} Nº ${numero}</strong> foi rejeitado pela SEFAZ ou sofreu uma falha.<br><br>Ao confirmar, o sistema irá <strong>atualizar a data de emissão</strong> e <strong>reenviar automaticamente</strong> os mesmos produtos para o emissor da SEFAZ, contornando o erro de nota atrasada.`;
            document.getElementById('modalRemitir').style.display = 'flex';
        }

        function fecharModalRemitir() {
            document.getElementById('modalRemitir').style.display = 'none';
        }

        async function confirmarRemissao() {
            const notaId = document.getElementById('remitir_nota_id').value;
            const btn = document.getElementById('btnConfirmarRemissao');

            btn.disabled = true;
            btn.innerText = "PROCESSANDO...";

            try {
                const response = await fetch('historico_notas.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ acao: 'remitir_nota', nota_id: notaId })
                });

                const data = await response.json();

                if (data.status === 'success') {
                    fecharModalRemitir();
                    iniciarPollingFila(data.queue_id, data.nota_id, 'remissao'); 
                } else {
                    mostrarModalAlerta('Atenção', data.message, 'error');
                    btn.disabled = false;
                    btn.innerText = "REMITIR AGORA";
                }
            } catch (error) {
                mostrarModalAlerta('Erro', 'Falha de comunicação com o servidor.', 'error');
                btn.disabled = false;
                btn.innerText = "REMITIR AGORA";
            }
        }

        // ==========================================
        // CANCELAMENTO
        // ==========================================
        function abrirModalCancelar(id, tipo, numero) {
            document.getElementById('cancelar_nota_id').value = id;
            document.getElementById('motivo_cancelamento').value = '';
            document.getElementById('cancelarText').innerHTML = `Você está solicitando o cancelamento da <strong>${tipo} Nº ${numero}</strong>. Esta ação é irreversível perante a SEFAZ.`;
            document.getElementById('modalCancelar').style.display = 'flex';
        }

        function fecharModalCancelar() {
            document.getElementById('modalCancelar').style.display = 'none';
        }

        async function confirmarCancelamento() {
            const notaId = document.getElementById('cancelar_nota_id').value;
            const motivo = document.getElementById('motivo_cancelamento').value.trim();
            const btn = document.getElementById('btnConfirmarCancelamento');

            if (motivo.length < 15) {
                mostrarModalAlerta('Atenção', 'O motivo do cancelamento deve ser claro e conter pelo menos 15 caracteres.', 'warning');
                return;
            }

            btn.disabled = true;
            btn.innerText = "PROCESSANDO...";

            try {
                const response = await fetch('historico_notas.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ acao: 'cancelar_nota', nota_id: notaId, motivo: motivo })
                });

                const data = await response.json();

                if (data.status === 'success') {
                    fecharModalCancelar();
                    iniciarPollingFila(data.queue_id, data.nota_id, 'cancelamento'); 
                } else if (data.status === 'success_instant') {
                    mostrarModalAlerta('Sucesso', data.message, 'success');
                    setTimeout(() => window.location.reload(), 2000);
                } else {
                    mostrarModalAlerta('Erro na SEFAZ', data.message, 'error');
                    btn.disabled = false;
                    btn.innerText = "CONFIRMAR";
                }
            } catch (error) {
                mostrarModalAlerta('Erro', 'Falha ao comunicar com o servidor.', 'error');
                btn.disabled = false;
                btn.innerText = "CONFIRMAR";
            }
        }

        function iniciarPollingFila(queueId, notaId, tipoAcao = 'remissao') {
            currentQueueId = queueId;
            currentNotaId = notaId;
            const modal = document.getElementById('modalStatusFila');
            const iconContainer = document.getElementById('statusIcon');
            const tituloContainer = document.getElementById('fila-titulo');
            const btnAcoes = document.getElementById('statusAcoes');

            modal.style.display = 'flex';
            iconContainer.innerHTML = '<div class="spinner"></div>';
            
            if (tipoAcao === 'devolucao') tituloContainer.innerText = 'Processando Devolução...';
            else if (tipoAcao === 'remissao') tituloContainer.innerText = 'Processando Reemissão...';
            else tituloContainer.innerText = 'Processando Cancelamento...';
            
            tituloContainer.style.color = "var(--cpxb-blue, #1565c0)";
            document.querySelector('#statusMessage p').innerText = "Aguardando resposta do servidor da SEFAZ...";
            btnAcoes.innerHTML = '';

            filaInterval = setInterval(async () => {
                try {
                    const res = await fetch('historico_notas.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ acao: 'consultar_fila_gateway', queue_id: queueId, nota_id: notaId, tipo_acao: tipoAcao })
                    });
                    
                    const result = await res.json();
                    
                    if (result.success && result.data) {
                        const fila = result.data;
                        
                        if (fila.status === 'erro' || fila.status === 'rejeitada' || (fila.status === 'pendente' && fila.ultimo_erro)) {
                            clearInterval(filaInterval);
                            exibirErroFila(fila.ultimo_erro || "Erro no processamento da nota.");
                        } else if (fila.status === 'concluido') {
                            clearInterval(filaInterval);
                            exibirSucessoFila(tipoAcao);
                        }
                    }
                } catch (e) {
                    console.error("Aviso: Falha na tentativa de consulta da fila.", e);
                }
            }, 3000);
        }

        function exibirErroFila(erroMessage) {
            const iconContainer = document.getElementById('statusIcon');
            const tituloContainer = document.getElementById('fila-titulo');
            const btnAcoes = document.getElementById('statusAcoes');

            iconContainer.innerHTML = '<div style="font-size: 55px; line-height:1; margin-bottom:15px; color: var(--cpxb-pink, #d81b60);">⚠️</div>';
            tituloContainer.innerText = "Aviso / Rejeição da SEFAZ";
            tituloContainer.style.color = "var(--cpxb-pink, #d81b60)";
            
            document.querySelector('#statusMessage p').innerText = erroMessage;
            
            btnAcoes.innerHTML = `<button class="btn-action" style="background:var(--cpxb-blue, #1565c0);" onclick="window.location.reload()">ENTENDIDO</button>`;
        }

        function exibirSucessoFila(tipoAcao) {
            const iconContainer = document.getElementById('statusIcon');
            const tituloContainer = document.getElementById('fila-titulo');
            const btnAcoes = document.getElementById('statusAcoes');

            iconContainer.innerHTML = '<div style="font-size: 55px; line-height:1; margin-bottom:15px; color: var(--success-color, #2e7d32);">✅</div>';
            tituloContainer.style.color = "var(--success-color, #2e7d32)";
            
            if (tipoAcao === 'devolucao') {
                tituloContainer.innerText = "Devolução Concluída!";
                document.querySelector('#statusMessage p').innerText = "A NF-e de Devolução foi autorizada na SEFAZ.";
            } else if (tipoAcao === 'remissao') {
                tituloContainer.innerText = "Transmissão Concluída!";
                document.querySelector('#statusMessage p').innerText = "A Nota Fiscal foi autorizada na SEFAZ.";
            } else {
                tituloContainer.innerText = "Nota Cancelada!";
                document.querySelector('#statusMessage p').innerText = "O cancelamento foi homologado com sucesso na SEFAZ.";
            }
            
            btnAcoes.innerHTML = `<button class="btn-action" style="background:var(--success-color, #2e7d32);" onclick="window.location.reload()">Concluir</button>`;
        }
    </script>
</body>
</html>