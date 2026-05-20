<?php
// Arquivo: /admin/atualiza_notas.php (CRON JOB)

// Proteção para rodar apenas no terminal (CRON) ou com token de segurança na URL
if (php_sapi_name() !== 'cli' && (!isset($_GET['token_cron']) || $_GET['token_cron'] !== 'SEC_CPXB_1234')) {
    die("Acesso negado.");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/cpxb_gateway.php';

$db = new Database();
$conn = $db->getConnection();

echo "[" . date('Y-m-d H:i:s') . "] [CRON] Iniciando sincronizacao de notas e cancelamentos...\n";

try {
    // 1. Encontra quais empresas possuem notas aguardando emissão OU cancelamento
    $stmt_empresas = $conn->query("
        SELECT DISTINCT nf.empresa_id, e.cpf_cnpj 
        FROM notas_fiscais nf 
        JOIN empresas e ON nf.empresa_id = e.id 
        WHERE nf.status IN ('assinada', 'cancelamento_pendente') AND nf.gateway_queue_id IS NOT NULL
    ");
    
    $empresas_pendentes = $stmt_empresas->fetchAll(PDO::FETCH_ASSOC);

    if (empty($empresas_pendentes)) {
        echo "[" . date('Y-m-d H:i:s') . "] [CRON] Nenhuma empresa com notas ou cancelamentos pendentes no momento.\n";
        exit();
    }

    // 2. Itera sobre cada empresa para sincronizar em lote
    foreach ($empresas_pendentes as $empresa) {
        $empresa_id = (int)$empresa['empresa_id'];
        $cnpj_empresa = $empresa['cpf_cnpj'];
        
        echo "\n[" . date('Y-m-d H:i:s') . "] [Sincronizando Empresa ID: $empresa_id | CNPJ: $cnpj_empresa]\n";

        // Busca todas as notas travadas desta empresa específica (Emissão e Cancelamento)
        $stmt_notas = $conn->prepare("
            SELECT id, numero, modelo, status 
            FROM notas_fiscais 
            WHERE empresa_id = ? AND status IN ('assinada', 'cancelamento_pendente') AND gateway_queue_id IS NOT NULL
        ");
        $stmt_notas->execute([$empresa_id]);
        $notas_locais = $stmt_notas->fetchAll(PDO::FETCH_ASSOC);

        if (empty($notas_locais)) continue;

        // Monta o payload que o Gateway entende
        $documentos_req = [];
        foreach ($notas_locais as $nota) {
            // Se modelo for 'SE' ou 'NFS', o tipo lá no gateway é 'servico'. Senão, é 'venda' (55 ou 65).
            $tipo_gateway = in_array($nota['modelo'], ['SE', 'NFS']) ? 'servico' : 'venda';
            
            $documentos_req[] = [
                'id_local' => $nota['id'],
                'numero'   => $nota['numero'],
                'tipo'     => $tipo_gateway
            ];
        }

        try {
            // Autentica no Gateway usando as credenciais desta empresa
            $auth = cpxbGatewayAuthenticate($conn, $empresa_id);
            $token = $auth['token'] ?? '';
            $base_url = rtrim($auth['base_url'] ?? '', '/');

            if (!$token || !$base_url) {
                echo "[" . date('Y-m-d H:i:s') . "]   -> Falha de autenticacao com o Gateway para esta empresa.\n";
                continue;
            }

            // Dispara requisição POST para o método de sincronização do Gateway
            $payload = [
                'cnpj' => $cnpj_empresa,
                'documentos' => $documentos_req
            ];

            $url_sync = $base_url . '/public/index.php?uri=sincronizar-nfes';
            $response = cpxbGatewayRequest('POST', $url_sync, $payload, $token);

            if (isset($response['success']) && $response['success'] && !empty($response['data']['dados'])) {
                
                $notas_retornadas = $response['data']['dados'];
                echo "[" . date('Y-m-d H:i:s') . "]   -> " . count($notas_retornadas) . " notas respondidas pelo Gateway.\n";

                // 3. Processa e atualiza o banco do ERP com a resposta do Gateway
                foreach ($notas_retornadas as $retorno) {
                    $id_local = (int)$retorno['id_local'];
                    $status_gw = $retorno['status'];
                    
                    // Encontra o status atual no ERP antes da atualização para lidar com os rejeitados do cancelamento
                    $idx = array_search($id_local, array_column($notas_locais, 'id'));
                    $status_anterior_erp = $idx !== false ? $notas_locais[$idx]['status'] : 'assinada';
                    
                    // Traduz o status do Gateway para o status do ERP
                    $status_erp = $status_anterior_erp; // Mantém o status original por padrão
                    
                    if ($status_gw === 'emitida' || $status_gw === 'autorizada') {
                        $status_erp = 'autorizada';
                    } elseif ($status_gw === 'rejeitada' || $status_gw === 'erro') {
                        // Se for uma rejeição de cancelamento, a nota volta a ser "autorizada" mas com a mensagem de erro da Sefaz
                        if ($status_anterior_erp === 'cancelamento_pendente') {
                            $status_erp = 'autorizada'; 
                        } else {
                            $status_erp = 'rejeitada';
                        }
                    } elseif ($status_gw === 'cancelada') {
                        $status_erp = 'cancelada';
                    }

                    // Se a nota continuou pendente no Gateway, ignoramos e deixamos para a próxima verificação do Cron
                    if ($status_gw === 'pendente' || $status_gw === 'processando') continue;

                    // Atualiza a tabela do ERP
                    $sql_update = "UPDATE notas_fiscais 
                                   SET status = ?, chave_acesso = ?, protocolo = ?, motivo_sefaz = ?, xml_path = ?, danfe_path = ? 
                                   WHERE id = ?";
                    
                    $stmt_update = $conn->prepare($sql_update);
                    $stmt_update->execute([
                        $status_erp,
                        $retorno['chave_acesso'] ?: null,
                        $retorno['protocolo'] ?: null,
                        $retorno['motivo'] ?: 'Processado pelo CRON',
                        $retorno['xml_file'] ?: null,
                        $retorno['pdf_file'] ?: null,
                        $id_local
                    ]);

                    // GATILHOS DE ATUALIZAÇÃO EM CASCATA NO ERP
                    if ($status_erp === 'autorizada' && $status_anterior_erp === 'assinada') {
                        // Aprova as tabelas pai (Vendas e Serviços) na emissão original
                        $conn->prepare("UPDATE notas_venda SET status = 'autorizada' WHERE id = (SELECT nota_venda_id FROM notas_fiscais WHERE id = ?)")->execute([$id_local]);
                        $conn->prepare("UPDATE notas_servico SET status = 'autorizada' WHERE numero_nota = ? AND empresa_id = ?")->execute([$retorno['numero'], $empresa_id]);
                    
                    } elseif ($status_erp === 'cancelada') {
                        // Estorna as tabelas pai e o financeiro caso seja efetivamente cancelada
                        $conn->prepare("UPDATE notas_venda SET status = 'cancelada' WHERE id = (SELECT nota_venda_id FROM notas_fiscais WHERE id = ?)")->execute([$id_local]);
                        $conn->prepare("UPDATE notas_servico SET status = 'cancelada' WHERE numero_nota = ? AND empresa_id = ?")->execute([$retorno['numero'], $empresa_id]);
                        
                        // Estorna o Financeiro associado à Nota de Serviço, se existir
                        $conn->prepare("UPDATE financeiro_contas SET status = 'cancelada', descricao = CONCAT('[CANCELADA] ', descricao) WHERE origem = 'nfse_servico' AND vinculo_id = (SELECT id FROM notas_servico WHERE numero_nota = ? AND empresa_id = ?)")->execute([$retorno['numero'], $empresa_id]);
                    }

                    echo "[" . date('Y-m-d H:i:s') . "]      [Nota ID Local: $id_local] -> Atualizada para '$status_erp'\n";
                }

            } else {
                echo "[" . date('Y-m-d H:i:s') . "]   -> Gateway nao retornou dados validos para sincronizacao.\n";
            }

        } catch (Exception $ex) {
            echo "[" . date('Y-m-d H:i:s') . "]   -> Erro ao processar empresa: " . $ex->getMessage() . "\n";
        }
    }

    echo "\n[" . date('Y-m-d H:i:s') . "] [CRON] Sincronizacao finalizada com sucesso.\n";

} catch (Throwable $e) {
    echo "[" . date('Y-m-d H:i:s') . "] [ERRO FATAL CRON] " . $e->getMessage() . "\n";
}