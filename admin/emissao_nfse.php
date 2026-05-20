<?php
// Arquivo: /admin/emissao_nfse.php
// Rastreador de Erros Ativado (Evita Erro 500 silencioso)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';
require_once __DIR__ . '/cpxb_gateway.php';

// Trava de Negócio: Módulo restrito a assinantes Premium
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: index.php");
    exit();
}

$db = new Database();
$conn = $db->getConnection();


// ==========================================
// UTILITÁRIOS NFS-e DINÂMICA
// ==========================================
if (!function_exists('cpxbNfseDecimal')) {
    function cpxbNfseDecimal(array $data, string $key, float $default = 0.0): float
    {
        $value = $data[$key] ?? $default;
        if (is_string($value)) {
            $value = str_replace(['R$', ' ', '.'], ['', '', ''], $value);
            $value = str_replace(',', '.', $value);
        }
        return round((float)$value, 2);
    }
}

if (!function_exists('cpxbNfseIssIncideNoLocalPrestacao')) {
    function cpxbNfseIssIncideNoLocalPrestacao(string $codigoTributacao): bool
    {
        $codigo = cpxbGatewayDigits($codigoTributacao);
        if ($codigo === '') return false;

        // Regras gerais derivadas da LC 116/03 e do Manual NFS-e Nacional:
        // por padrão o ISS incide no município do estabelecimento prestador;
        // os códigos abaixo costumam ter incidência no local da execução/prestação.
        $codigosLocalPrestacao = [
            '030401','030402','030403','030404','030405',
            '070201','070202','070301','070401','070501','070502','070601','070602','070701','070801','070901','071001','071101','071201','071301','071401','071501','071601','071701','071801','071901','072001','072101','072201',
            '110101','110201','110301','110401',
            '120101','120201','120301','120401','120501','120601','120701','120801','120901','120902','120903','121001','121101','121201','121301','121401','121501','121601','121701',
            '160101','160102','160103','160104','160201',
            '170501','171001','171002',
            '200101','200102','200201','200301',
            '220101',
        ];

        return in_array($codigo, $codigosLocalPrestacao, true);
    }
}


if (!function_exists('cpxbNfseTableExists')) {
    function cpxbNfseTableExists(PDO $conn, string $table): bool
    {
        static $cache = [];
        if (isset($cache[$table])) return $cache[$table];
        try {
            $stmt = $conn->prepare("SHOW TABLES LIKE ?");
            $stmt->execute([$table]);
            $cache[$table] = (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
        return $cache[$table];
    }
}

if (!function_exists('cpxbNfseTableColumnExists')) {
    function cpxbNfseTableColumnExists(PDO $conn, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (isset($cache[$key])) return $cache[$key];
        try {
            $stmt = $conn->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
            $stmt->execute([$column]);
            $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
        return $cache[$key];
    }
}

if (!function_exists('cpxbNfseOnlyDigits')) {
    function cpxbNfseOnlyDigits(?string $value): string
    {
        return preg_replace('/\D/', '', (string)$value);
    }
}

if (!function_exists('cpxbNfseNormalizeText')) {
    function cpxbNfseNormalizeText(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        $value = function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
        $from = ['Á','À','Â','Ã','Ä','É','È','Ê','Ë','Í','Ì','Î','Ï','Ó','Ò','Ô','Õ','Ö','Ú','Ù','Û','Ü','Ç','Ñ'];
        $to   = ['A','A','A','A','A','E','E','E','E','I','I','I','I','O','O','O','O','O','U','U','U','U','C','N'];
        return str_replace($from, $to, $value);
    }
}

if (!function_exists('cpxbNfseMunicipioIbgeFromDb')) {
    function cpxbNfseMunicipioIbgeFromDb(PDO $conn, string $municipio, string $uf = ''): string
    {
        if (!cpxbNfseTableExists($conn, 'nfse_municipios')) return '';
        $municipioNorm = cpxbNfseNormalizeText($municipio);
        $uf = strtoupper(trim($uf));
        if ($municipioNorm === '') return '';

        $sql = "SELECT codigo_ibge FROM nfse_municipios WHERE (nome_sem_acento = ? OR nome = ?)";
        $params = [$municipioNorm, $municipio];
        if ($uf !== '') {
            $sql .= " AND uf = ?";
            $params[] = $uf;
        }
        $sql .= " ORDER BY uf, nome LIMIT 1";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return (string)($stmt->fetchColumn() ?: '');
    }
}

if (!function_exists('cpxbNfseJson')) {
    function cpxbNfseJson(array $payload): void
    {
        ini_set('display_errors', 0);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit();
    }
}

if (!function_exists('cpxbNfseSearchMunicipios')) {
    function cpxbNfseSearchMunicipios(PDO $conn, string $q, int $limit = 20): array
    {
        $q = trim($q);
        $limit = max(1, min($limit, 50));
        if ($q === '' || strlen($q) < 2) return [];

        if (!cpxbNfseTableExists($conn, 'nfse_municipios')) {
            $fallback = [
                ['codigo_ibge' => '3205200', 'nome' => 'VILA VELHA', 'uf' => 'ES'],
                ['codigo_ibge' => '3205309', 'nome' => 'VITORIA', 'uf' => 'ES'],
                ['codigo_ibge' => '3205002', 'nome' => 'SERRA', 'uf' => 'ES'],
                ['codigo_ibge' => '3201308', 'nome' => 'CARIACICA', 'uf' => 'ES'],
                ['codigo_ibge' => '3205101', 'nome' => 'VIANA', 'uf' => 'ES'],
                ['codigo_ibge' => '3202405', 'nome' => 'GUARAPARI', 'uf' => 'ES'],
                ['codigo_ibge' => '3550308', 'nome' => 'SAO PAULO', 'uf' => 'SP'],
                ['codigo_ibge' => '3304557', 'nome' => 'RIO DE JANEIRO', 'uf' => 'RJ'],
            ];
            $needle = cpxbNfseNormalizeText($q);
            return array_values(array_filter($fallback, fn($m) => str_contains(cpxbNfseNormalizeText($m['nome'] . ' ' . $m['uf'] . ' ' . $m['codigo_ibge']), $needle)));
        }

        $qNorm = cpxbNfseNormalizeText($q);
        $qDigits = cpxbNfseOnlyDigits($q);
        $where = "(nome LIKE ? OR nome_sem_acento LIKE ? OR uf LIKE ?)";
        $params = ['%' . $q . '%', '%' . $qNorm . '%', '%' . strtoupper($q) . '%'];
        if ($qDigits !== '') {
            $where .= " OR codigo_ibge LIKE ?";
            $params[] = '%' . $qDigits . '%';
        }
        $sql = "SELECT codigo_ibge, nome, nome_sem_acento, uf FROM nfse_municipios WHERE {$where} ORDER BY nome_sem_acento, uf LIMIT {$limit}";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('cpxbNfseSearchAtividades')) {
    function cpxbNfseSearchAtividades(PDO $conn, string $q, int $limit = 20): array
    {
        $q = trim($q);
        $limit = max(1, min($limit, 50));
        if ($q === '' || strlen($q) < 2) return [];
        $qDigits = cpxbNfseOnlyDigits($q);

        $sql = "SELECT codigo, descricao FROM nfse_atividades WHERE descricao LIKE ?";
        $params = ['%' . $q . '%'];
        if ($qDigits !== '') {
            $sql .= " OR REPLACE(REPLACE(codigo,'.',''),'-','') LIKE ? OR codigo LIKE ?";
            $params[] = '%' . $qDigits . '%';
            $params[] = '%' . $q . '%';
        }
        $sql .= " ORDER BY codigo LIMIT {$limit}";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('cpxbNfseSearchCodigosMunicipais')) {
    function cpxbNfseSearchCodigosMunicipais(PDO $conn, string $q, string $municipioIbge = '', int $limit = 20): array
    {
        $q = trim($q);
        $limit = max(1, min($limit, 50));
        if ($q === '' || strlen($q) < 1) return [];
        if (!cpxbNfseTableExists($conn, 'nfse_codigos_municipais')) return [];
        $qDigits = cpxbNfseOnlyDigits($q);

        $where = [];
        $params = [];
        if ($municipioIbge !== '') {
            $where[] = "municipio_ibge = ?";
            $params[] = $municipioIbge;
        }
        $where[] = "(codigo_municipal LIKE ? OR descricao LIKE ?" . ($qDigits !== '' ? " OR REPLACE(REPLACE(codigo_municipal,'.',''),'-','') LIKE ?" : "") . ")";
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
        if ($qDigits !== '') $params[] = '%' . $qDigits . '%';

        $sql = "SELECT municipio_ibge, codigo_municipal, codigo_nacional, descricao, aliquota_sugerida, iss_retido_padrao FROM nfse_codigos_municipais WHERE " . implode(' AND ', $where) . " ORDER BY codigo_municipal LIMIT {$limit}";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('cpxbNfseSearchNbs')) {
    function cpxbNfseSearchNbs(PDO $conn, string $q, int $limit = 20): array
    {
        $q = trim($q);
        $limit = max(1, min($limit, 50));
        if ($q === '' || strlen($q) < 2) return [];
        if (!cpxbNfseTableExists($conn, 'nfse_nbs')) return [];
        $qDigits = cpxbNfseOnlyDigits($q);
        $sql = "SELECT codigo, descricao FROM nfse_nbs WHERE descricao LIKE ?";
        $params = ['%' . $q . '%'];
        if ($qDigits !== '') {
            $sql .= " OR REPLACE(REPLACE(codigo,'.',''),'-','') LIKE ? OR codigo LIKE ?";
            $params[] = '%' . $qDigits . '%';
            $params[] = '%' . $q . '%';
        }
        $sql .= " ORDER BY codigo LIMIT {$limit}";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

// ==========================================
// API REST INTERNA DE CATÁLOGOS / AUTOCOMPLETE
// ==========================================
$catalogAction = $_GET['acao'] ?? '';
if (in_array($catalogAction, ['buscar_municipios', 'buscar_codigos_nacionais', 'buscar_codigos_municipais', 'buscar_nbs'], true)) {
    try {
        $q = (string)($_GET['q'] ?? '');
        $limit = (int)($_GET['limit'] ?? 20);
        if ($catalogAction === 'buscar_municipios') {
            cpxbNfseJson(['status' => 'success', 'data' => cpxbNfseSearchMunicipios($conn, $q, $limit)]);
        }
        if ($catalogAction === 'buscar_codigos_nacionais') {
            cpxbNfseJson(['status' => 'success', 'data' => cpxbNfseSearchAtividades($conn, $q, $limit)]);
        }
        if ($catalogAction === 'buscar_codigos_municipais') {
            cpxbNfseJson(['status' => 'success', 'data' => cpxbNfseSearchCodigosMunicipais($conn, $q, cpxbNfseOnlyDigits($_GET['municipio_ibge'] ?? ''), $limit)]);
        }
        if ($catalogAction === 'buscar_nbs') {
            cpxbNfseJson(['status' => 'success', 'data' => cpxbNfseSearchNbs($conn, $q, $limit)]);
        }
    } catch (Throwable $e) {
        cpxbNfseJson(['status' => 'error', 'message' => $e->getMessage(), 'data' => []]);
    }
}

// ==========================================
// API REST INTERNA (PROCESSAMENTO DPS / POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); // Desativa avisos visuais do PHP para não corromper o JSON
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {

        // =========================================================
        // LIMPEZA LOCAL DE FALHAS (NFS-e atinge 3 tabelas)
        // =========================================================
        if ($acao === 'limpar_falha_local') {
            $queue_id = (int)($data['queue_id'] ?? 0);
            if ($queue_id > 0) {
                // Descobre o ID do serviço para limpar o financeiro
                $stmt = $conn->prepare("SELECT id FROM notas_servico WHERE empresa_id = ? AND gateway_queue_id = ?");
                $stmt->execute([$sessao_empresa_id, $queue_id]);
                $ns_id = $stmt->fetchColumn();

                // 1. Limpa Nota Fiscal genérica
                $conn->prepare("DELETE FROM notas_fiscais WHERE empresa_id = ? AND gateway_queue_id = ?")->execute([$sessao_empresa_id, $queue_id]);
                
                if ($ns_id) {
                    // 2. Limpa o Financeiro vinculado
                    $conn->prepare("DELETE FROM financeiro_contas WHERE empresa_id = ? AND origem = 'nfse_servico' AND vinculo_id = ?")->execute([$sessao_empresa_id, $ns_id]);
                    // 3. Limpa a Nota de Serviço
                    $conn->prepare("DELETE FROM notas_servico WHERE id = ?")->execute([$ns_id]);
                }
            }
            echo json_encode(['status' => 'success']);
            exit();
        }

        // =========================================================
        // PROXYS: CONSULTAR E DELETAR FILA NO GATEWAY COM AUTENTICAÇÃO
        // =========================================================
        if ($acao === 'consultar_fila_gateway' || $acao === 'remover_fila_gateway') {
            $queue_id = (int)($data['queue_id'] ?? 0);
            
            try {
                $auth = cpxbGatewayAuthenticate($conn, $sessao_empresa_id); 
                $token = $auth['token'] ?? '';
                $base_url = $auth['base_url'] ?? '';
                
                if (!$token) {
                    throw new Exception('Falha ao obter o token de autenticação do Gateway.');
                }
                
                if ($acao === 'consultar_fila_gateway') {
                    $url = $base_url . '/public/index.php?uri=consultar-fila&id=' . $queue_id;
                    $response = cpxbGatewayRequest('GET', $url, [], $token);
                } else {
                    $url = $base_url . '/public/index.php?uri=remover-fila&id=' . $queue_id;
                    $response = cpxbGatewayRequest('DELETE', $url, [], $token);
                    
                    // Ação Unificada: Apaga da fila e também remove os registros locais (NFS-e usa 3 tabelas)
                    $stmt = $conn->prepare("SELECT id FROM notas_servico WHERE empresa_id = ? AND gateway_queue_id = ?");
                    $stmt->execute([$sessao_empresa_id, $queue_id]);
                    $ns_id = $stmt->fetchColumn();

                    $conn->prepare("DELETE FROM notas_fiscais WHERE empresa_id = ? AND gateway_queue_id = ?")->execute([$sessao_empresa_id, $queue_id]);
                    if ($ns_id) {
                        $conn->prepare("DELETE FROM financeiro_contas WHERE empresa_id = ? AND origem = 'nfse_servico' AND vinculo_id = ?")->execute([$sessao_empresa_id, $ns_id]);
                        $conn->prepare("DELETE FROM notas_servico WHERE id = ?")->execute([$ns_id]);
                    }
                }
                
                echo json_encode($response);
                
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit();
        }

        if ($acao === 'emitir_nfse') {
            $cliente_id = (int)($data['cliente_id'] ?? 0);
            $valor_servico = (float)($data['valor_servico'] ?? 0);
            $codigo_servico = trim((string)($data['codigo_servico'] ?? ''));
            $codigo_tributacao = trim((string)($data['codigo_tributacao'] ?? ''));
            $codigo_tributacao_municipal = trim((string)($data['codigo_tributacao_municipal'] ?? ''));
            $codigo_nbs = trim((string)($data['codigo_nbs'] ?? ''));
            $exigibilidade_iss = (int)($data['exigibilidade_iss'] ?? 1);
            $tp_imunidade = trim((string)($data['tp_imunidade'] ?? ''));
            $numero_processo_susp = trim((string)($data['numero_processo_susp'] ?? ''));
            $reg_esp_trib = trim((string)($data['reg_esp_trib'] ?? '0'));
            $municipio_prest = trim((string)($data['municipio_prestacao'] ?? ''));
            $municipio_prest_ibge_input = cpxbNfseOnlyDigits((string)($data['municipio_prestacao_ibge'] ?? ''));
            $municipio_prest_uf_input = strtoupper(trim((string)($data['municipio_prestacao_uf'] ?? '')));
            $municipio_incidencia = trim((string)($data['municipio_incidencia'] ?? ''));
            $municipio_incidencia_ibge_input = cpxbNfseOnlyDigits((string)($data['municipio_incidencia_ibge'] ?? ''));
            $municipio_incidencia_uf_input = strtoupper(trim((string)($data['municipio_incidencia_uf'] ?? '')));
            $regra_incidencia = trim((string)($data['regra_incidencia'] ?? 'auto'));
            $iss_retido_flag = trim((string)($data['iss_retido'] ?? '1')); // 1=Não, 2=Sim
            $discriminacao = cpxbGatewayUpper((string)($data['discriminacao'] ?? ''));
            $inf_comp_extra = trim((string)($data['inf_comp_extra'] ?? ''));

            $v_mat = cpxbNfseDecimal($data, 'v_mat', 0);
            $v_subempreit = cpxbNfseDecimal($data, 'v_subempreit', 0);
            $v_out_ded = cpxbNfseDecimal($data, 'v_out_ded', 0);
            $v_deducao_reducao = cpxbNfseDecimal($data, 'v_deducao_reducao', 0);
            $v_desc_incond = cpxbNfseDecimal($data, 'v_desc_incond', 0);
            $v_desc_cond = cpxbNfseDecimal($data, 'v_desc_cond', 0);
            $aliquota_iss_payload = round((float)($data['aliquota_iss'] ?? 0), 4);

            $ret_ir = cpxbNfseDecimal($data, 'ret_ir', 0);
            $ret_pis = cpxbNfseDecimal($data, 'ret_pis', 0);
            $ret_cofins = cpxbNfseDecimal($data, 'ret_cofins', 0);
            $ret_csll = cpxbNfseDecimal($data, 'ret_csll', 0);
            $ret_inss = cpxbNfseDecimal($data, 'ret_inss', 0);

            if ($cliente_id <= 0) {
                throw new Exception('Tomador do servico nao informado.');
            }
            if ($valor_servico <= 0) {
                throw new Exception('Valor do servico deve ser maior que zero.');
            }
            if ($codigo_servico === '') {
                throw new Exception('Codigo do servico obrigatorio.');
            }
            if ($municipio_prest === '') {
                throw new Exception('Municipio da prestacao obrigatorio.');
            }
            if ($discriminacao === '') {
                throw new Exception('Discriminacao do servico obrigatoria.');
            }
            if ($exigibilidade_iss === 5 && !in_array($tp_imunidade, ['1','2','3','4','5','6'])) {
                throw new Exception('Tipo de imunidade (tp_imunidade) é obrigatório quando ISS = Imunidade.');
            }

            // ATUALIZADO: Agora busca também a coluna 'prox_numero_nfse'
            $stmt_f_gateway = $conn->prepare("
                SELECT e.*, cf.aliquota_iss, cf.prox_numero_nfse
                FROM empresas e
                LEFT JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id
                WHERE e.id = ?
            ");
            $stmt_f_gateway->execute([$sessao_empresa_id]);
            $fiscal_gateway = $stmt_f_gateway->fetch(PDO::FETCH_ASSOC);

            if (!$fiscal_gateway) {
                throw new Exception('Empresa emitente nao encontrada.');
            }

            if ($aliquota_iss_payload <= 0) {
                $aliquota_iss_payload = round((float)($fiscal_gateway['aliquota_iss'] ?? 0), 4);
            }

            if ($exigibilidade_iss === 1 && ($aliquota_iss_payload < 2 || $aliquota_iss_payload > 5)) {
                throw new Exception('Alíquota do ISS inválida para operação tributável. Informe percentual entre 2% e 5%.');
            }

            if ($exigibilidade_iss !== 1) {
                // Não incidência, isenção, exportação, imunidade e suspensão não podem gerar retenção de ISS.
                $iss_retido_flag = '1';
            }

            $base_iss_previa = max(0, $valor_servico - $v_desc_incond - $v_deducao_reducao);
            $valor_iss_apurado = ($exigibilidade_iss === 1) ? round($base_iss_previa * ($aliquota_iss_payload / 100), 2) : 0.00;
            $ret_iss = ($iss_retido_flag === '2') ? $valor_iss_apurado : 0.00;

            $valor_liquido = $valor_servico - $v_desc_incond - $v_desc_cond - ($ret_iss + $ret_ir + $ret_pis + $ret_cofins + $ret_csll + $ret_inss);
            if ($valor_liquido < 0) {
                throw new Exception('O valor das retenções/descontos não pode ser superior ao valor do serviço.');
            }

            $stmt_c_gateway = $conn->prepare("SELECT * FROM clientes WHERE id = ? AND empresa_id = ?");
            $stmt_c_gateway->execute([$cliente_id, $sessao_empresa_id]);
            $cliente_gateway = $stmt_c_gateway->fetch(PDO::FETCH_ASSOC);

            if (!$cliente_gateway) {
                throw new Exception('Tomador do servico nao localizado ou sem permissao.');
            }

            $usuario_gateway_id = cpxbGatewayResolveUserId($conn, (int)$sessao_empresa_id);
            $usuario_gateway_nome = cpxbGatewayCurrentUserName();

            $ufEmitente = strtoupper(!empty($fiscal_gateway['estado']) ? (string)$fiscal_gateway['estado'] : 'ES');
            $emitente_ibge = cpxbNfseMunicipioIbgeFromDb($conn, (string)($fiscal_gateway['cidade'] ?? ''), $ufEmitente);
            if ($emitente_ibge === '') {
                $emitente_ibge = cpxbGatewayMunicipioIbge((string)($fiscal_gateway['cidade'] ?? ''), $ufEmitente);
            }

            $prestacao_ibge = $municipio_prest_ibge_input;
            if ($prestacao_ibge === '') {
                $prestacao_ibge = cpxbNfseMunicipioIbgeFromDb($conn, $municipio_prest, $municipio_prest_uf_input !== '' ? $municipio_prest_uf_input : $ufEmitente);
            }
            if ($prestacao_ibge === '') {
                $prestacao_ibge = cpxbGatewayMunicipioIbge($municipio_prest, $municipio_prest_uf_input !== '' ? $municipio_prest_uf_input : $ufEmitente);
            }
            if ($prestacao_ibge === '') {
                throw new Exception('Município da prestação inválido. Selecione um município da lista para preencher o código IBGE.');
            }

            $tomador_uf = strtoupper((string)($cliente_gateway['estado'] ?? $ufEmitente));
            $tomador_ibge = cpxbNfseMunicipioIbgeFromDb($conn, (string)($cliente_gateway['cidade'] ?? ''), $tomador_uf);
            if ($tomador_ibge === '') {
                $tomador_ibge = cpxbGatewayMunicipioIbge((string)($cliente_gateway['cidade'] ?? ''), $tomador_uf);
            }
            $c_trib_nac = cpxbGatewayDigits($codigo_tributacao !== '' ? $codigo_tributacao : $codigo_servico);

            if ($c_trib_nac === '') {
                throw new Exception('Codigo de tributacao nacional obrigatorio para a NFS-e.');
            }

            if ($municipio_incidencia === '') {
                if ($regra_incidencia === 'prestacao') {
                    $municipio_incidencia = $municipio_prest;
                } elseif ($regra_incidencia === 'tomador') {
                    $municipio_incidencia = (string)($cliente_gateway['cidade'] ?? '');
                } elseif ($regra_incidencia === 'prestador') {
                    $municipio_incidencia = (string)($fiscal_gateway['cidade'] ?? '');
                } else {
                    $municipio_incidencia = cpxbNfseIssIncideNoLocalPrestacao($c_trib_nac)
                        ? $municipio_prest
                        : (string)($fiscal_gateway['cidade'] ?? $municipio_prest);
                }
            }

            $incidencia_ibge = $municipio_incidencia_ibge_input;
            if ($incidencia_ibge === '') {
                $incidencia_ibge = cpxbNfseMunicipioIbgeFromDb($conn, $municipio_incidencia, $municipio_incidencia_uf_input !== '' ? $municipio_incidencia_uf_input : $ufEmitente);
            }
            if ($incidencia_ibge === '') {
                $incidencia_ibge = cpxbGatewayMunicipioIbge($municipio_incidencia, $municipio_incidencia_uf_input !== '' ? $municipio_incidencia_uf_input : $ufEmitente);
            }
            if ($incidencia_ibge === '') {
                throw new Exception('Município de incidência inválido. Selecione um município da lista para preencher o código IBGE.');
            }

            // ==========================================
            // LÓGICA INTELIGENTE DE NUMERAÇÃO (NFS-e / SE)
            // ==========================================
            $stmt_max = $conn->prepare("SELECT MAX(numero) FROM notas_fiscais WHERE empresa_id = ? AND modelo = 'SE'");
            $stmt_max->execute([$sessao_empresa_id]);
            $max_banco = (int)$stmt_max->fetchColumn();

            $prox_config = (int)($fiscal_gateway['prox_numero_nfse'] ?? 1);
            if ($prox_config <= 0) $prox_config = 1;

            // Define o número real (O maior entre o banco+1 e a configuração fiscal)
            $numero_nfse_calculado = max($prox_config, $max_banco + 1);

            $gateway_result = cpxbGatewayEmitirServico($conn, (int)$sessao_empresa_id, [
                'numero' => $numero_nfse_calculado, // Enviando o número calculado para o Gateway
                'dps' => [
                    'serie' => '1',
                    'dCompet' => date('Y-m-d'),
                    'cLocEmi' => $emitente_ibge !== '' ? $emitente_ibge : '3205200',
                    'xLocEmi' => cpxbGatewayUpper((string)($fiscal_gateway['cidade'] ?? $municipio_prest)),
                ],
                'prest' => [
                    'doc' => cpxbGatewayDigits((string)($fiscal_gateway['cpf_cnpj'] ?? '')),
                    'fone' => cpxbGatewayDigits((string)($fiscal_gateway['telefone'] ?? '')),
                    'email' => trim((string)($fiscal_gateway['email'] ?? '')),
                ],
                'toma' => [
                    'tipo' => strlen(cpxbGatewayDigits((string)($cliente_gateway['cpf_cnpj'] ?? ''))) === 11 ? 'CPF' : 'CNPJ',
                    'doc' => cpxbGatewayDigits((string)($cliente_gateway['cpf_cnpj'] ?? '')),
                    'xNome' => cpxbGatewayUpper((string)($cliente_gateway['nome_razao_social'] ?? 'TOMADOR')),
                    'IM' => cpxbGatewayDigits((string)($cliente_gateway['inscricao_municipal'] ?? '')),
                    'fone' => cpxbGatewayDigits((string)($cliente_gateway['telefone'] ?? '')),
                    'email' => trim((string)($cliente_gateway['email'] ?? '')),
                    'end' => [
                        'CEP' => cpxbGatewayDigits((string)($cliente_gateway['cep'] ?? '')),
                        'xLgr' => cpxbGatewayUpper((string)($cliente_gateway['rua'] ?? '')),
                        'nro' => trim((string)($cliente_gateway['numero'] ?? '')) ?: 'S/N',
                        'xCpl' => cpxbGatewayUpper((string)($cliente_gateway['complemento'] ?? '')),
                        'xBairro' => cpxbGatewayUpper((string)($cliente_gateway['bairro'] ?? '')),
                        'cMun' => $tomador_ibge !== '' ? $tomador_ibge : ($prestacao_ibge !== '' ? $prestacao_ibge : '3205200'),
                        'UF' => strtoupper(trim((string)($cliente_gateway['estado'] ?? 'ES'))),
                        'endNac' => [
                            'cMun' => $tomador_ibge !== '' ? $tomador_ibge : ($prestacao_ibge !== '' ? $prestacao_ibge : '3205200'),
                            'CEP' => cpxbGatewayDigits((string)($cliente_gateway['cep'] ?? '')),
                        ],
                    ],
                ],
                'serv' => [
                    'locPrest' => [
                        'cLocPrestacao' => $prestacao_ibge !== '' ? $prestacao_ibge : ($emitente_ibge !== '' ? $emitente_ibge : '3205200'),
                        'xLocPrestacao' => cpxbGatewayUpper($municipio_prest),
                        'cPaisPrestacao' => '1058',
                    ],
                    'cServ' => [
                        'cTribNac' => $c_trib_nac,
                        'cTribMun' => preg_replace('/[^0-9A-Za-z]/', '', $codigo_tributacao_municipal),
                        'xDescServ' => $discriminacao,
                        'cNBS' => cpxbGatewayDigits($codigo_nbs),
                    ],
                ],
                'valores' => [
                    'vServPrest' => [
                        'vServ' => round($valor_servico, 2),
                        'vMat' => round($v_mat, 2),
                        'vSubEmpreit' => round($v_subempreit, 2),
                        'vOutDed' => round($v_out_ded, 2),
                    ],
                    'vDescCondIncond' => [
                        'vDescIncond' => round($v_desc_incond, 2),
                        'vDescCond' => round($v_desc_cond, 2),
                    ],
                    'vDedRed' => [
                        'vDR' => round($v_deducao_reducao, 2),
                    ],
                    'trib' => [
                        'tribMun' => [
                            'tribISSQN' => (string)$exigibilidade_iss,
                            'tpRetISSQN' => $iss_retido_flag === '2' ? '2' : '1',
                            'pAliq' => $exigibilidade_iss === 1 ? $aliquota_iss_payload : 0,
                            'cMunIncid' => $incidencia_ibge,
                            'regEspTrib' => $reg_esp_trib !== '' ? $reg_esp_trib : '0',
                            'tpImunidade' => $exigibilidade_iss === 5 ? $tp_imunidade : null,
                            'nProcessoSusp' => in_array($exigibilidade_iss, [6, 7], true) ? $numero_processo_susp : null,
                        ],
                        'tribFed' => [
                            'vIRRF' => round($ret_ir, 2),
                            'vPrevSoc' => round($ret_inss, 2),
                            'vPIS' => round($ret_pis, 2),
                            'vCOFINS' => round($ret_cofins, 2),
                            'vCSLL' => round($ret_csll, 2),
                        ],
                    ],
                ],
                'infComp' => trim('Solicitado via CPXB ERP' . ($usuario_gateway_nome !== '' ? ' por ' . $usuario_gateway_nome : '') . ($inf_comp_extra !== '' ? ' | ' . $inf_comp_extra : '')),
            ]);

            $gateway_data = $gateway_result['data'];
            
            // Assume o número retornado pelo Gateway, se for zero, assume o que calculamos localmente
            $numero_rps_gateway = (int)($gateway_data['numero_rps'] ?? $numero_nfse_calculado);
            $queue_id_gateway = (int)($gateway_data['queue_id'] ?? 0);
            $gateway_nfe_id = (int)($gateway_data['nfe_id'] ?? 0);
            $gateway_message = trim((string)($gateway_data['message'] ?? 'RPS enviado ao CPXB Gateway.'));

            if ($numero_rps_gateway <= 0 || $queue_id_gateway <= 0) {
                throw new Exception('O CPXB Gateway nao retornou numero RPS ou fila.');
            }

            $motivo_gateway = 'Solicitacao enviada ao CPXB Gateway. Fila #' . $queue_id_gateway . '.';
            if ($gateway_message !== '') {
                $motivo_gateway .= ' ' . $gateway_message;
            }

            $status_fin = (isset($data['forma_pgto']) && in_array($data['forma_pgto'], ['dinheiro', 'pix'], true)) ? 'pago' : 'pendente';
            $data_pgto = ($status_fin === 'pago') ? date('Y-m-d') : null;

            $conn->beginTransaction();

            cpxbGatewayInsertRow($conn, 'notas_fiscais', [
                'empresa_id' => (int)$sessao_empresa_id,
                'cliente_id' => $cliente_id,
                'natureza_operacao' => 'PRESTACAO DE SERVICOS',
                'modelo' => 'SE',
                'serie' => '1',
                'numero' => $numero_rps_gateway,
                'status' => 'assinada',
                'motivo_sefaz' => $motivo_gateway,
                'valor_total' => round($valor_servico, 2),
                'data_emissao' => date('Y-m-d H:i:s'),
                'gateway_queue_id' => $queue_id_gateway,
                'gateway_nfe_id' => $gateway_nfe_id > 0 ? $gateway_nfe_id : null,
                'gateway_status' => 'pendente',
                'gateway_message' => $gateway_message,
            ]);

            $nota_servico_id = cpxbGatewayInsertRow($conn, 'notas_servico', [
                'empresa_id' => (int)$sessao_empresa_id,
                'cliente_id' => $cliente_id,
                'usuario_id' => $usuario_gateway_id,
                'numero_nota' => $numero_rps_gateway,
                'status' => 'digitacao',
                'valor_total' => round($valor_servico, 2),
                'data_emissao' => date('Y-m-d H:i:s'),
                'gateway_queue_id' => $queue_id_gateway,
                'gateway_nfe_id' => $gateway_nfe_id > 0 ? $gateway_nfe_id : null,
                'gateway_status' => 'pendente',
                'gateway_message' => $gateway_message,
            ]);

            $desc_fin = 'NFS-e/RPS #' . $numero_rps_gateway . ' - Tomador: ' . substr((string)$cliente_gateway['nome_razao_social'], 0, 35);
            cpxbGatewayInsertRow($conn, 'financeiro_contas', [
                'empresa_id' => (int)$sessao_empresa_id,
                'tipo' => 'receber',
                'descricao' => $desc_fin,
                'valor' => round($valor_liquido, 2),
                'data_vencimento' => date('Y-m-d'),
                'data_pagamento' => $data_pgto,
                'status' => $status_fin,
                'origem' => 'nfse_servico',
                'vinculo_id' => $nota_servico_id,
                'categoria' => 'PRESTACAO SERVICOS',
            ]);

            $conn->commit();

            echo json_encode([
                'status' => 'success',
                'numero_rps' => $numero_rps_gateway,
                'queue_id' => $queue_id_gateway,
                'message' => $gateway_message,
            ]);
            exit();
        }
    } catch (Throwable $e) { 
        if ($conn->inTransaction()) $conn->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit();
    }
}

// ==========================================
// PREPARAÇÃO DE DADOS PARA A VIEW (GET)
// ==========================================
$aliquota_iss_view = 0.00;
$aliquota_pis_view = 0.00;
$aliquota_cofins_view = 0.00;
$cidade_emitente = '';
$lista_clientes = [];
$lista_atividades = [];

try {
    // ATUALIZADO: Busca também as alíquotas de PIS e COFINS
    $stmt_f_view = $conn->prepare("SELECT e.cidade, cf.aliquota_iss, cf.aliquota_pis, cf.aliquota_cofins FROM empresas e LEFT JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id WHERE e.id = ?");
    $stmt_f_view->execute([$sessao_empresa_id]);
    $row_f = $stmt_f_view->fetch(PDO::FETCH_ASSOC);
    if ($row_f) {
        $aliquota_iss_view = (float)$row_f['aliquota_iss'];
        $aliquota_pis_view = (float)$row_f['aliquota_pis'];
        $aliquota_cofins_view = (float)$row_f['aliquota_cofins'];
        $cidade_emitente = $row_f['cidade'];
    }

    $stmt_c = $conn->prepare("SELECT id, nome_razao_social, cpf_cnpj, inscricao_municipal, email, cidade, estado FROM clientes WHERE empresa_id = ? ORDER BY nome_razao_social ASC");
    $stmt_c->execute([$sessao_empresa_id]);
    $lista_clientes = $stmt_c->fetchAll(PDO::FETCH_ASSOC);

    // Nova Tabela de Atividades da LC 116/03
    try {
        $stmt_ativ = $conn->query("SELECT codigo, descricao FROM nfse_atividades ORDER BY codigo ASC");
        if ($stmt_ativ) {
            $lista_atividades = $stmt_ativ->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {}

} catch (Throwable $e) {
    $erro_banco = "Erro ao carregar banco de dados: " . $e->getMessage();
}

$clientes_json = json_encode($lista_clientes);
$atividades_json = json_encode($lista_atividades);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Emissão NFS-e Nacional | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }

        /* TRAVA DE SCROLL HORIZONTAL ISOLADA */
        html, body {
            max-width: 100vw;
            overflow-x: hidden;
        }

        /* HEADER NATIVO S/ OVERRIDES GLOBAIS */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; margin: 0; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        /* ESTRUTURA GERAL FLEX */
        .main-container {
            display: flex;
            min-height: calc(100vh - 60px); 
            width: 100%;
            max-width: 100vw;
        }
        
        .content { 
            flex: 1;
            padding: 20px 0 !important; 
            background: var(--bg-light, #f4f6f8); 
            width: 100%;
            max-width: 100%;
            overflow-x: hidden;
        }

        .content-wrapper { 
            width: 95%; 
            max-width: 1600px;
            margin: 0 auto; 
            padding-top: 15px; 
            padding-bottom: 50px; 
        }

        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }

        .grid-nfse { 
            display: grid; 
            grid-template-columns: minmax(0, 1fr) 400px; 
            gap: 20px; 
            align-items: start; 
            width: 100%;
        }

        .grid-nfse > div, .grid-nfse > aside { min-width: 0; max-width: 100%; }

        /* PAINÉIS E FORMULÁRIOS */
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        
        .form-group { display: flex; flex-direction: column; min-width: 0; margin-bottom: 15px; position: relative; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-3 { grid-column: span 3; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.85rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; max-width: 100%; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .form-control[type="number"] { font-family: monospace; font-size: 1.1rem; }
        
        /* ESTILOS DO AUTOCOMPLETE */
        .autocomplete-container { position: relative; width: 100%; }
        .autocomplete-list {
            position: absolute; top: 100%; left: 0; width: 100%; background: #fff;
            border: 2px solid var(--cpxb-blue, #1565c0); border-top: none; border-radius: 0 0 8px 8px;
            max-height: 250px; overflow-y: auto; z-index: 10000; display: none; box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }
        .autocomplete-item { padding: 12px 15px; cursor: pointer; border-bottom: 1px solid #eceff1; font-size: 0.95rem; color: #37474f; display: flex; align-items: center; transition: 0.1s; }
        .autocomplete-item:last-child { border-bottom: none; }
        .autocomplete-item.active, .autocomplete-item:hover { background: #e3f2fd; color: #1565c0; }
        .item-code { font-weight: 900; color: var(--cpxb-blue, #1565c0); margin-right: 15px; }
        .item-desc { flex: 1; font-weight: bold; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }
        .sub-title { font-size: 0.95rem; color: #666; margin-bottom: 0; font-weight: bold; }
        
        /* CARD LATERAL (RESUMO E RETENÇÕES) */
        .summary-card { background: #fff; border-radius: 8px; border-top: 5px solid var(--cpxb-pink, #d81b60); padding: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        
        .retencao-box { background: #fdfdfd; border: 1px solid #eee; padding: 15px; border-radius: 6px; margin-bottom: 20px; }
        .retencao-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
        .retencao-row label { font-size: 0.85rem; color: #555; width: 80px; }
        .retencao-row input { width: 120px; padding: 6px; font-size: 0.9rem; text-align: right; border: 1px solid #ccc; border-radius: 4px; transition: 0.3s; }

        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 15px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 1rem; text-transform: uppercase; transition: 0.3s; width: 100%; text-align: center; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }

        /* MODAIS */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 800px; max-width: 95vw; max-height: 90vh; overflow-y: auto; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        .modal-status-fila { width: 450px; text-align: center; border-top-color: var(--cpxb-blue, #1565c0); }
        
        .spinner { width: 45px; height: 45px; border: 5px solid #f3f3f3; border-top: 5px solid var(--cpxb-blue, #1565c0); border-radius: 50%; animation: spin 1s linear infinite; margin: 0 auto 15px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        /* MODAL ALERTA CUSTOMIZADO */
        #modal-alerta { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.85); z-index: 10010; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .alerta-box { background: #fff; width: 400px; border-radius: 12px; padding: 30px; box-shadow: 0 15px 40px rgba(0,0,0,0.3); display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px; }
        .alerta-icon { font-size: 3.5rem; line-height: 1; margin-bottom: 10px; }
        .alerta-title { font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase; }
        .alerta-msg { font-size: 1rem; color: #546e7a; margin-bottom: 10px; }
        .btn-alerta-ok { color: #fff; border: none; padding: 12px 30px; font-weight: 900; font-size: 1.1rem; border-radius: 6px; cursor: pointer; text-transform: uppercase; transition: 0.2s; width: 100%; }
        .btn-alerta-ok:hover { filter: brightness(1.1); }

        /* RESPONSIVIDADE */
        @media (max-width: 1024px) { 
            .grid-nfse { grid-template-columns: 1fr; } 
        }
        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-3, .form-group.span-4 { grid-column: 1 / -1; }
            .form-panel, .summary-card { padding: 15px; }
        }
    </style>
</head>
<body>

    <div id="modal-alerta">
        <div class="alerta-box" id="alerta-box">
            <div id="alerta-icon" class="alerta-icon">ℹ️</div>
            <h3 id="alerta-title" class="alerta-title">Atenção</h3>
            <p id="alerta-msg" class="alerta-msg">Mensagem aqui</p>
            <button class="btn-alerta-ok" id="btn-alerta-ok" onclick="fecharModalAlerta()">OK [ENTER]</button>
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
                    <div>
                        <h2>Nova NFS-e Padrão Nacional (DPS)</h2>
                        <p>Emissão unificada de Declaração de Prestação de Serviços via ICP-Brasil.</p>
                    </div>
                </div>

                <?php if (isset($erro_banco)): ?>
                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">
                        <?php echo htmlspecialchars($erro_banco); ?>
                    </div>
                <?php endif; ?>

                <div class="grid-nfse">
                    
                    <div class="form-panel" style="display: block; margin-bottom: 0;">
                        
                        <div class="section-title" style="margin-top:0;">1. Identificação do Tomador</div>
                        
                        <div class="form-group autocomplete-container">
                            <label>Cliente / Tomador do Serviço *</label>
                            <input type="text" id="cliente_busca" class="form-control" placeholder="Clique para ver ou digite Nome / CPF..." autocomplete="off">
                            <input type="hidden" id="cliente_id">
                            <div id="cliente_resultados" class="autocomplete-list"></div>
                        </div>

                        <div class="section-title" style="margin-top: 25px;">2. Configuração Tributária Nacional</div>
                        <div class="form-grid">
                            <div class="form-group span-2 autocomplete-container">
                                <label>Município da Prestação *</label>
                                <input type="text" id="municipio_prestacao" class="form-control" value="<?php echo htmlspecialchars($cidade_emitente); ?>" placeholder="Digite cidade/UF ou código IBGE..." autocomplete="off">
                                <input type="hidden" id="municipio_prestacao_ibge">
                                <input type="hidden" id="municipio_prestacao_uf">
                                <div id="municipio_prestacao_resultados" class="autocomplete-list"></div>
                                <small id="municipio_prestacao_info" style="color:#777; margin-top:4px;">Selecione na lista para gravar o código IBGE.</small>
                            </div>
                            <div class="form-group span-2 autocomplete-container">
                                <label>Município de Incidência do ISSQN *</label>
                                <input type="text" id="municipio_incidencia" class="form-control" value="<?php echo htmlspecialchars($cidade_emitente); ?>" placeholder="Digite cidade/UF ou código IBGE..." autocomplete="off">
                                <input type="hidden" id="municipio_incidencia_ibge">
                                <input type="hidden" id="municipio_incidencia_uf">
                                <div id="municipio_incidencia_resultados" class="autocomplete-list"></div>
                                <small id="municipio_incidencia_info" style="color:#777; margin-top:4px;">Auto: regra geral usa o município do prestador; exceções usam local da prestação.</small>
                            </div>
                            <div class="form-group span-2">
                                <label>Regra de Incidência</label>
                                <select id="regra_incidencia" class="form-control" onchange="atualizarRegrasFiscais()">
                                    <option value="auto">Automática pela atividade</option>
                                    <option value="prestador">Município do prestador</option>
                                    <option value="prestacao">Município da prestação</option>
                                    <option value="tomador">Município do tomador</option>
                                </select>
                            </div>
                            <div class="form-group span-2">
                                <label>Exigibilidade do ISS *</label>
                                <select id="exigibilidade_iss" class="form-control">
                                    <option value="1">1 - Exigível (Regra Geral)</option>
                                    <option value="2">2 - Não Incidência</option>
                                    <option value="3">3 - Isenção</option>
                                    <option value="4">4 - Exportação</option>
                                    <option value="5">5 - Imunidade</option>
                                    <option value="6">6 - Exigibilidade Suspensa Judicial</option>
                                    <option value="7">7 - Exigibilidade Suspensa Administrativa</option>
                                </select>
                                <!-- Campo aparece APENAS quando exigibilidade = 5 (Imunidade) -->
                                    <div class="form-group span-2" id="grupo_imunidade" style="display:none;">
                                        <label>Tipo de Imunidade *</label>
                                        <select id="tp_imunidade" class="form-control">
                                            <option value="">-- Selecione --</option>
                                            <option value="1">1 - Patrimônio, renda ou serviços (art. 150, VI, a, CF)</option>
                                            <option value="2">2 - Templos de qualquer culto (art. 150, VI, b, CF)</option>
                                            <option value="3">3 - Partidos políticos (art. 150, VI, c, CF)</option>
                                            <option value="4">4 - Entidade sindical dos trabalhadores (art. 150, VI, c, CF)</option>
                                            <option value="5">5 - Instituição de educação ou assistência social (art. 150, VI, c, CF)</option>
                                            <option value="6">6 - Livros, jornais, periódicos e papel (art. 150, VI, d, CF)</option>
                                        </select>
                                    </div>
                            </div>
                        </div>

                        <div class="section-title" style="margin-top: 25px;">3. Detalhes do Serviço</div>
                        <div class="form-grid">
                            <div class="form-group span-2 autocomplete-container">
                                <label>Código do Serviço (LC 116/03) *</label>
                                <input type="text" id="servico_busca" class="form-control" placeholder="Digite código ou descrição..." autocomplete="off">
                                <input type="hidden" id="codigo_servico">
                                <div id="servico_resultados" class="autocomplete-list"></div>
                            </div>

                            <div class="form-group span-2 autocomplete-container">
                                <label>Cód. Tributação Nacional</label>
                                <input type="text" id="codigo_tributacao" class="form-control" placeholder="Digite código ou descrição nacional..." autocomplete="off">
                                <div id="codigo_tributacao_resultados" class="autocomplete-list"></div>
                                <small style="color:#777; margin-top:4px;">Tabela nacional da NFS-e. Ao selecionar, as regras fiscais são recalculadas.</small>
                            </div>
                            <div class="form-group span-2 autocomplete-container">
                                <label>Cód. Tributação Municipal</label>
                                <input type="text" id="codigo_tributacao_municipal" class="form-control" placeholder="Digite código municipal ou descrição..." autocomplete="off">
                                <div id="codigo_tributacao_municipal_resultados" class="autocomplete-list"></div>
                                <small style="color:#777; margin-top:4px;">Opcional. Se houver cadastro municipal, a busca considera o município de incidência.</small>
                            </div>
                            <div class="form-group span-2 autocomplete-container">
                                <label>Código NBS</label>
                                <input type="text" id="codigo_nbs" class="form-control" placeholder="Digite NBS ou descrição..." autocomplete="off">
                                <div id="codigo_nbs_resultados" class="autocomplete-list"></div>
                            </div>
                            <div class="form-group span-2">
                                <label>Regime Especial Tributação</label>
                                <select id="reg_esp_trib" class="form-control">
                                    <option value="0">0 - Nenhum</option>
                                    <option value="1">1 - Microempresa Municipal</option>
                                    <option value="2">2 - Estimativa</option>
                                    <option value="3">3 - Sociedade Profissionais</option>
                                    <option value="4">4 - Cooperativa</option>
                                    <option value="5">5 - MEI</option>
                                    <option value="6">6 - ME/EPP Simples Nacional</option>
                                </select>
                            </div>
                            <div class="form-group span-4" id="grupo_suspensao" style="display:none;">
                                <label>Nº Processo Suspensão</label>
                                <input type="text" id="numero_processo_susp" class="form-control" placeholder="Obrigatório quando exigibilidade suspensa">
                            </div>
                            <div class="form-group span-4" style="margin-bottom: 0;">
                                <label>Discriminação do Serviço (Corpo da Nota) *</label>
                                <textarea id="discriminacao" class="form-control" rows="6" placeholder="Descreva de forma detalhada o serviço prestado..."></textarea>
                            </div>
                        </div>
                    </div>

                    <aside>
                        <div class="summary-card">
                            <div class="section-title" style="margin-top:0;">Composição Financeira</div>
                            
                            <div class="form-group" style="margin-bottom: 15px;">
                                <label>Valor Bruto do Serviço (R$) *</label>
                                <input type="number" id="valor_servico" class="form-control" step="0.01" style="font-size: 1.4rem; color: var(--cpxb-blue);" oninput="calcularTotal()">
                            </div>

                            <div class="retencao-box" style="background:#f7fbff; border-color:#d7e7ff;">
                                <div class="retencao-row">
                                    <label style="width:145px;">Alíquota ISS %</label>
                                    <input type="number" id="aliquota_iss" value="<?php echo number_format($aliquota_iss_view, 2, '.', ''); ?>" min="0" max="5" step="0.01" class="form-control" oninput="calcularTotal()">
                                </div>
                                <div class="retencao-row">
                                    <label style="width:145px;">ISS Retido?</label>
                                    <select id="iss_retido" class="form-control" style="width:120px; padding:6px;" onchange="calcularTotal()">
                                        <option value="1" selected>Não</option>
                                        <option value="2">Sim</option>
                                    </select>
                                </div>
                                <div class="retencao-row">
                                    <label style="width:145px;">ISS Apurado</label>
                                    <input type="number" id="iss_apurado" value="0.00" step="0.01" class="form-control" readonly style="background-color:#eef5ff;">
                                </div>
                            </div>

                            <div class="section-title" style="margin-top: 15px; font-size:0.95rem;">Deduções / Descontos</div>
                            <div class="retencao-box">
                                <div class="retencao-row"><label>Mat.</label><input type="number" id="v_mat" value="0.00" step="0.01" class="form-control" oninput="calcularTotal()"></div>
                                <div class="retencao-row"><label>Sub Emp.</label><input type="number" id="v_subempreit" value="0.00" step="0.01" class="form-control" oninput="calcularTotal()"></div>
                                <div class="retencao-row"><label>Out Ded.</label><input type="number" id="v_out_ded" value="0.00" step="0.01" class="form-control" oninput="calcularTotal()"></div>
                                <div class="retencao-row"><label>Red. BC</label><input type="number" id="v_deducao_reducao" value="0.00" step="0.01" class="form-control" oninput="calcularTotal()"></div>
                                <div class="retencao-row"><label>Desc Inc.</label><input type="number" id="v_desc_incond" value="0.00" step="0.01" class="form-control" oninput="calcularTotal()"></div>
                                <div class="retencao-row"><label>Desc Cond.</label><input type="number" id="v_desc_cond" value="0.00" step="0.01" class="form-control" oninput="calcularTotal()"></div>
                            </div>

                            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px dashed #ccc; padding-bottom: 5px; margin-bottom: 10px; margin-top: 10px;">
                                <div class="sub-title" style="border: none; margin: 0; padding: 0;">Retenções de Impostos (R$)</div>
                                <button type="button" id="btnManual" onclick="toggleManual()" style="background: #eee; border: 1px solid #ccc; border-radius: 4px; padding: 4px 8px; font-size: 0.75rem; cursor: pointer; font-weight: bold; color: #555; transition: 0.3s;">Preenchimento Manual</button>
                            </div>

                            <div class="retencao-box">
                                <div class="retencao-row">
                                    <label>ISS Retido</label>
                                    <input type="number" id="ret_iss" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()" readonly style="background-color: #f5f5f5;">
                                </div>
                                <div class="retencao-row">
                                    <label>IR</label>
                                    <input type="number" id="ret_ir" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()" readonly style="background-color: #f5f5f5;">
                                </div>
                                <div class="retencao-row">
                                    <label>PIS</label>
                                    <input type="number" id="ret_pis" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()" readonly style="background-color: #f5f5f5;">
                                </div>
                                <div class="retencao-row">
                                    <label>COFINS</label>
                                    <input type="number" id="ret_cofins" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()" readonly style="background-color: #f5f5f5;">
                                </div>
                                <div class="retencao-row">
                                    <label>CSLL</label>
                                    <input type="number" id="ret_csll" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()" readonly style="background-color: #f5f5f5;">
                                </div>
                                <div class="retencao-row">
                                    <label>INSS</label>
                                    <input type="number" id="ret_inss" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()" readonly style="background-color: #f5f5f5;">
                                </div>
                            </div>
                            
                            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 1.2rem; background: var(--bg-light, #f4f6f8); padding: 10px; border-radius: 6px; border: 1px solid #ccc;">
                                <strong style="color: #333;">LÍQUIDO:</strong>
                                <strong id="display_total" style="color:var(--success-color, #2e7d32);">R$ 0,00</strong>
                            </div>

                            <div style="margin-top: 25px;">
                                <label style="font-weight:bold; font-size:0.8rem; color:#666;">ENTRADA NO FINANCEIRO</label>
                                <select id="forma_pgto" class="form-control">
                                    <option value="pix">PIX (Baixa Automática)</option>
                                    <option value="dinheiro">Dinheiro (Baixa Automática)</option>
                                    <option value="boleto">Boleto / A Prazo (Pendente)</option>
                                </select>
                            </div>

                            <div style="margin-top: 15px;">
                                <label style="font-weight:bold; font-size:0.8rem; color:#666;">INFORMAÇÕES COMPLEMENTARES</label>
                                <textarea id="inf_comp_extra" class="form-control" rows="3" placeholder="Ex.: NBS: 1.1507.20.00 | contrato, período, observações..."></textarea>
                            </div>

                            <button class="btn-action" id="btnEmitir" style="margin-top: 25px;" onclick="emitirNfse()">
                                ASSINAR E TRANSMITIR DPS
                            </button>
                            <p style="font-size: 0.7rem; color: #999; text-align: center; margin-top: 10px; line-height: 1.4;">
                                Comunicação via Web Service (Ambiente Nacional)<br>Assinatura Padrão ICP-Brasil
                            </p>
                        </div>
                    </aside>

                </div>
            </div> </main>
    </div>

    <div id="modalStatusFila" class="modal-overlay">
        <div class="modal-content modal-status-fila">
            <div id="statusIcon">
                <div class="spinner"></div>
            </div>
            <div id="statusMessage" style="margin-bottom: 25px;">
                <h3 style="color:var(--cpxb-blue, #1565c0); margin-bottom: 5px;">Processando Emissão</h3>
                <p style="color: var(--text-muted);">Enviando documento e aguardando resposta da SEFAZ...</p>
            </div>
            <div id="statusAcoes" style="display: flex; flex-direction: column; gap: 10px;">
                </div>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const clientesDB = <?php echo $clientes_json; ?>;
        const atividadesDB = <?php echo $atividades_json; ?>;

        let filaInterval = null;
        let currentQueueId = null;

        const aliquotas = {
            iss: <?php echo $aliquota_iss_view; ?>,
            pis: <?php echo $aliquota_pis_view; ?>,
            cofins: <?php echo $aliquota_cofins_view; ?>,
            ir: 0.00,
            csll: 0.00,
            inss: 0.00
        };
        const cidadeEmitente = <?php echo json_encode($cidade_emitente); ?>;
        let clienteSelecionado = null;
        const codigosIncidenciaLocal = new Set([
            '030401','030402','030403','030404','030405',
            '070201','070202','070301','070401','070501','070502','070601','070602','070701','070801','070901','071001','071101','071201','071301','071401','071501','071601','071701','071801','071901','072001','072101','072201',
            '110101','110201','110301','110401',
            '120101','120201','120301','120401','120501','120601','120701','120801','120901','120902','120903','121001','121101','121201','121301','121401','121501','121601','121701',
            '160101','160102','160103','160104','160201','170501','171001','171002','200101','200102','200201','200301','220101'
        ]);
        
        let isManual = false;

        // ==========================================
        // SISTEMA DE ALERTAS CUSTOMIZADOS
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

        function fecharModalAlerta() {
            document.getElementById('modal-alerta').style.display = 'none';
        }

        document.addEventListener('keydown', function(e) {
            if (document.getElementById('modal-alerta').style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    fecharModalAlerta();
                }
            }
        });

        // ==========================================
        // AUTOCOMPLETE CLIENTE
        // ==========================================
        const inputCliente = document.getElementById('cliente_busca');
        const listCliente = document.getElementById('cliente_resultados');
        let indexClienteSel = -1;

        function renderClienteList(filtrados) {
            listCliente.innerHTML = '';
            if (filtrados.length === 0) {
                listCliente.style.display = 'none';
                return;
            }
            filtrados.forEach((c) => {
                const div = document.createElement('div');
                div.className = 'autocomplete-item';
                div.innerHTML = `<span class="item-code" style="min-width:140px">${c.cpf_cnpj || 'S/D'}</span> <span class="item-desc">${c.nome_razao_social}</span>`;
                div.onclick = () => selecionarCliente(c);
                listCliente.appendChild(div);
            });
            listCliente.style.display = 'block';
        }

        function selecionarCliente(c) {
            clienteSelecionado = c;
            document.getElementById('cliente_id').value = c.id;
            inputCliente.value = `${c.cpf_cnpj || 'S/D'} - ${c.nome_razao_social}`;
            listCliente.style.display = 'none';

            // Sugestão dinâmica: se o tomador tem cidade cadastrada, assume inicialmente
            // que o serviço será prestado no município do tomador. O usuário pode alterar.
            if (c.cidade) {
                document.getElementById('municipio_prestacao').value = c.cidade;
                document.getElementById('municipio_prestacao_ibge').value = '';
                document.getElementById('municipio_prestacao_uf').value = '';
            }
            atualizarRegrasFiscais();
            document.getElementById('municipio_prestacao').focus();
        }

        inputCliente.addEventListener('focus', function() {
            if(!document.getElementById('cliente_id').value) renderClienteList(clientesDB.slice(0, 50));
        });

        inputCliente.addEventListener('input', function() {
            document.getElementById('cliente_id').value = ''; 
            const t = this.value.toLowerCase().trim();
            indexClienteSel = -1;
            
            if (t.length === 0) {
                renderClienteList(clientesDB.slice(0, 50));
                return;
            }

            const f = clientesDB.filter(c => 
                c.nome_razao_social.toLowerCase().includes(t) || 
                (c.cpf_cnpj && c.cpf_cnpj.includes(t))
            ).slice(0, 20);
            renderClienteList(f);
        });

        inputCliente.addEventListener('keydown', function(e) {
            const items = listCliente.getElementsByClassName('autocomplete-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if(listCliente.style.display === 'block') {
                    indexClienteSel++;
                    if (indexClienteSel >= items.length) indexClienteSel = 0;
                    destacarItem(items, indexClienteSel);
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if(listCliente.style.display === 'block') {
                    indexClienteSel--;
                    if (indexClienteSel < 0) indexClienteSel = items.length - 1;
                    destacarItem(items, indexClienteSel);
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if(listCliente.style.display === 'block' && indexClienteSel > -1) {
                    items[indexClienteSel].click();
                }
            } else if (e.key === 'Escape') {
                listCliente.style.display = 'none';
            }
        });

        // ==========================================
        // AUTOCOMPLETE CÓDIGO DE SERVIÇO LC 116/03
        // ==========================================
        const inputServico = document.getElementById('servico_busca');
        const listServico = document.getElementById('servico_resultados');
        let indexServicoSel = -1;

        function renderServicoList(filtrados) {
            listServico.innerHTML = '';
            if (filtrados.length === 0) {
                listServico.style.display = 'none';
                return;
            }
            filtrados.forEach((s) => {
                const div = document.createElement('div');
                div.className = 'autocomplete-item';
                div.innerHTML = `<span class="item-code" style="min-width:80px">${s.codigo}</span> <span class="item-desc">${s.descricao}</span>`;
                div.onclick = () => selecionarServico(s);
                listServico.appendChild(div);
            });
            listServico.style.display = 'block';
        }

        function selecionarServico(s) {
            document.getElementById('codigo_servico').value = s.codigo;
            inputServico.value = `${s.codigo} - ${s.descricao}`;
            if (!document.getElementById('codigo_tributacao').value) {
                document.getElementById('codigo_tributacao').value = String(s.codigo || '').replace(/\D/g, '');
            }
            
            // Preenche automaticamente a discriminação do serviço para facilitar
            const desc = document.getElementById('discriminacao');
            if (desc.value.trim() === '') {
                desc.value = s.descricao.toUpperCase();
            }

            atualizarRegrasFiscais();
            listServico.style.display = 'none';
            document.getElementById('discriminacao').focus();
        }

        inputServico.addEventListener('focus', function() {
            if(!document.getElementById('codigo_servico').value) renderServicoList(atividadesDB.slice(0, 50));
        });

        inputServico.addEventListener('input', function() {
            document.getElementById('codigo_servico').value = ''; 
            const t = this.value.toLowerCase().trim();
            indexServicoSel = -1;
            
            if (t.length === 0) {
                renderServicoList(atividadesDB.slice(0, 50));
                return;
            }

            const f = atividadesDB.filter(s => 
                s.descricao.toLowerCase().includes(t) || 
                (s.codigo && s.codigo.includes(t))
            ).slice(0, 30);
            renderServicoList(f);
        });

        inputServico.addEventListener('keydown', function(e) {
            const items = listServico.getElementsByClassName('autocomplete-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if(listServico.style.display === 'block') {
                    indexServicoSel++;
                    if (indexServicoSel >= items.length) indexServicoSel = 0;
                    destacarItem(items, indexServicoSel);
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if(listServico.style.display === 'block') {
                    indexServicoSel--;
                    if (indexServicoSel < 0) indexServicoSel = items.length - 1;
                    destacarItem(items, indexServicoSel);
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if(listServico.style.display === 'block' && indexServicoSel > -1) {
                    items[indexServicoSel].click();
                }
            } else if (e.key === 'Escape') {
                listServico.style.display = 'none';
            }
        });

        // Utilitário para destacar item com teclado
        function destacarItem(items, index) {
            Array.from(items).forEach(item => item.classList.remove('active'));
            if (items[index]) {
                items[index].classList.add('active');
                items[index].scrollIntoView({ block: 'nearest' });
            }
        }

        // Fechar listas ao clicar fora
        document.addEventListener('click', function(e) {
            if (e.target !== inputCliente && !listCliente.contains(e.target)) listCliente.style.display = 'none';
            if (e.target !== inputServico && !listServico.contains(e.target)) listServico.style.display = 'none';
            document.querySelectorAll('.autocomplete-list').forEach(list => {
                if (!list.contains(e.target) && !list.previousElementSibling?.contains?.(e.target)) {
                    if (!['cliente_resultados','servico_resultados'].includes(list.id)) list.style.display = 'none';
                }
            });
        });


        // ==========================================
        // AUTOCOMPLETE REMOTO / CATÁLOGOS NFS-e
        // ==========================================
        function debounce(fn, delay = 250) {
            let timer = null;
            return function(...args) {
                clearTimeout(timer);
                timer = setTimeout(() => fn.apply(this, args), delay);
            };
        }

        async function buscarCatalogo(acao, q, extra = {}) {
            if (!q || String(q).trim().length < 2) return [];
            const params = new URLSearchParams({ acao, q: String(q).trim(), limit: '30' });
            Object.entries(extra).forEach(([k, v]) => {
                if (v !== undefined && v !== null && String(v) !== '') params.set(k, String(v));
            });
            const res = await fetch(`emissao_nfse.php?${params.toString()}`, { headers: { 'Accept': 'application/json' } });
            const json = await res.json();
            return json && json.status === 'success' && Array.isArray(json.data) ? json.data : [];
        }

        function escapeHtml(v) {
            return String(v ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
        }

        function montarAutocompleteRemoto({inputId, listId, acao, extraParams, renderItem, onSelect}) {
            const input = document.getElementById(inputId);
            const list = document.getElementById(listId);
            if (!input || !list) return;
            let selectedIndex = -1;
            let currentItems = [];

            function fechar() {
                list.style.display = 'none';
                selectedIndex = -1;
            }

            function destacar() {
                Array.from(list.children).forEach((el, idx) => el.classList.toggle('active', idx === selectedIndex));
                if (list.children[selectedIndex]) list.children[selectedIndex].scrollIntoView({ block: 'nearest' });
            }

            async function pesquisar() {
                const q = input.value;
                currentItems = await buscarCatalogo(acao, q, typeof extraParams === 'function' ? extraParams() : (extraParams || {}));
                list.innerHTML = '';
                selectedIndex = -1;
                if (!currentItems.length) {
                    fechar();
                    return;
                }
                currentItems.forEach((item, idx) => {
                    const div = document.createElement('div');
                    div.className = 'autocomplete-item';
                    div.innerHTML = renderItem(item);
                    div.onclick = () => {
                        onSelect(item);
                        fechar();
                    };
                    list.appendChild(div);
                });
                list.style.display = 'block';
            }

            input.addEventListener('input', debounce(() => {
                // invalida código oculto quando o usuário edita manualmente município
                if (inputId === 'municipio_prestacao') {
                    document.getElementById('municipio_prestacao_ibge').value = '';
                    document.getElementById('municipio_prestacao_uf').value = '';
                    document.getElementById('municipio_prestacao_info').innerText = 'Selecione na lista para gravar o código IBGE.';
                }
                if (inputId === 'municipio_incidencia') {
                    document.getElementById('municipio_incidencia_ibge').value = '';
                    document.getElementById('municipio_incidencia_uf').value = '';
                    document.getElementById('municipio_incidencia_info').innerText = 'Selecione na lista para gravar o código IBGE.';
                }
                pesquisar();
            }, 250));

            input.addEventListener('focus', () => {
                if (input.value.trim().length >= 2) pesquisar();
            });

            input.addEventListener('keydown', function(e) {
                if (list.style.display !== 'block') return;
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    selectedIndex = selectedIndex + 1 >= currentItems.length ? 0 : selectedIndex + 1;
                    destacar();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    selectedIndex = selectedIndex - 1 < 0 ? currentItems.length - 1 : selectedIndex - 1;
                    destacar();
                } else if (e.key === 'Enter') {
                    if (selectedIndex >= 0 && currentItems[selectedIndex]) {
                        e.preventDefault();
                        onSelect(currentItems[selectedIndex]);
                        fechar();
                    }
                } else if (e.key === 'Escape') {
                    fechar();
                }
            });
        }

        function selecionarMunicipio(prefixo, m, atualizar = true) {
            document.getElementById(prefixo).value = `${m.nome} - ${m.uf}`;
            document.getElementById(prefixo + '_ibge').value = m.codigo_ibge || '';
            document.getElementById(prefixo + '_uf').value = m.uf || '';
            const info = document.getElementById(prefixo + '_info');
            if (info) info.innerText = `IBGE: ${m.codigo_ibge || 'S/D'} | UF: ${m.uf || 'S/D'}`;
            if (atualizar) atualizarRegrasFiscais();
        }

        montarAutocompleteRemoto({
            inputId: 'municipio_prestacao',
            listId: 'municipio_prestacao_resultados',
            acao: 'buscar_municipios',
            renderItem: m => `<span class="item-code" style="min-width:95px">${escapeHtml(m.codigo_ibge)}</span><span class="item-desc">${escapeHtml(m.nome)} - ${escapeHtml(m.uf)}</span>`,
            onSelect: m => selecionarMunicipio('municipio_prestacao', m, true)
        });

        montarAutocompleteRemoto({
            inputId: 'municipio_incidencia',
            listId: 'municipio_incidencia_resultados',
            acao: 'buscar_municipios',
            renderItem: m => `<span class="item-code" style="min-width:95px">${escapeHtml(m.codigo_ibge)}</span><span class="item-desc">${escapeHtml(m.nome)} - ${escapeHtml(m.uf)}</span>`,
            onSelect: m => selecionarMunicipio('municipio_incidencia', m, true)
        });

        montarAutocompleteRemoto({
            inputId: 'codigo_tributacao',
            listId: 'codigo_tributacao_resultados',
            acao: 'buscar_codigos_nacionais',
            renderItem: s => `<span class="item-code" style="min-width:95px">${escapeHtml(s.codigo)}</span><span class="item-desc">${escapeHtml(s.descricao)}</span>`,
            onSelect: s => {
                document.getElementById('codigo_tributacao').value = String(s.codigo || '').replace(/\D/g, '');
                if (!document.getElementById('codigo_servico').value) document.getElementById('codigo_servico').value = s.codigo || '';
                if (!inputServico.value) inputServico.value = `${s.codigo} - ${s.descricao}`;
                atualizarRegrasFiscais();
            }
        });

        montarAutocompleteRemoto({
            inputId: 'codigo_tributacao_municipal',
            listId: 'codigo_tributacao_municipal_resultados',
            acao: 'buscar_codigos_municipais',
            extraParams: () => ({ municipio_ibge: document.getElementById('municipio_incidencia_ibge').value }),
            renderItem: s => `<span class="item-code" style="min-width:95px">${escapeHtml(s.codigo_municipal)}</span><span class="item-desc">${escapeHtml(s.descricao || s.codigo_nacional || '')}</span>`,
            onSelect: s => {
                document.getElementById('codigo_tributacao_municipal').value = s.codigo_municipal || '';
                if (s.codigo_nacional && !document.getElementById('codigo_tributacao').value) document.getElementById('codigo_tributacao').value = String(s.codigo_nacional).replace(/\D/g, '');
                if (s.aliquota_sugerida && parseFloat(s.aliquota_sugerida) > 0) document.getElementById('aliquota_iss').value = parseFloat(s.aliquota_sugerida).toFixed(2);
                if (s.iss_retido_padrao === '1' || s.iss_retido_padrao === '2') document.getElementById('iss_retido').value = s.iss_retido_padrao;
                atualizarRegrasFiscais();
            }
        });

        montarAutocompleteRemoto({
            inputId: 'codigo_nbs',
            listId: 'codigo_nbs_resultados',
            acao: 'buscar_nbs',
            renderItem: n => `<span class="item-code" style="min-width:120px">${escapeHtml(n.codigo)}</span><span class="item-desc">${escapeHtml(n.descricao)}</span>`,
            onSelect: n => {
                document.getElementById('codigo_nbs').value = String(n.codigo || '').replace(/\D/g, '');
                const inf = document.getElementById('inf_comp_extra');
                if (inf && !inf.value.includes('NBS:')) inf.value = (`NBS: ${n.codigo} | ` + inf.value).trim();
            }
        });

        // ==========================================
        // CÁLCULOS E RETENÇÕES
        // ==========================================
        function toggleManual() {
            isManual = !isManual;
            const btn = document.getElementById('btnManual');
            const inputs = document.querySelectorAll('.calc-ret');
            
            if (isManual) {
                btn.style.background = 'var(--cpxb-pink, #d81b60)';
                btn.style.color = '#fff';
                btn.style.borderColor = 'var(--cpxb-pink, #d81b60)';
                btn.innerText = 'Modo Manual Ativo';
                
                inputs.forEach(input => {
                    input.removeAttribute('readonly');
                    input.style.backgroundColor = '#fff';
                });
            } else {
                btn.style.background = '#eee';
                btn.style.color = '#555';
                btn.style.borderColor = '#ccc';
                btn.innerText = 'Preenchimento Manual';
                
                inputs.forEach(input => {
                    input.setAttribute('readonly', true);
                    input.style.backgroundColor = '#f5f5f5';
                });
                calcularTotal();
            }
        }

        document.querySelectorAll('.calc-ret').forEach(input => {
            input.addEventListener('input', calcularTotal);
        });

        function limparCodigo(valor) {
            return String(valor || '').replace(/\D/g, '');
        }

        function codigoIncideNoLocalPrestacao() {
            const cod = limparCodigo(document.getElementById('codigo_tributacao').value || document.getElementById('codigo_servico').value);
            return codigosIncidenciaLocal.has(cod);
        }

        function atualizarRegrasFiscais() {
            const regra = document.getElementById('regra_incidencia').value;
            const municipioPrestacao = document.getElementById('municipio_prestacao').value || cidadeEmitente;
            const municipioTomador = clienteSelecionado && clienteSelecionado.cidade ? clienteSelecionado.cidade : municipioPrestacao;
            const campoIncid = document.getElementById('municipio_incidencia');
            const campoIncidIbge = document.getElementById('municipio_incidencia_ibge');
            const campoIncidUf = document.getElementById('municipio_incidencia_uf');

            if (regra === 'prestador') {
                campoIncid.value = cidadeEmitente || municipioPrestacao;
                campoIncidIbge.value = '';
                campoIncidUf.value = '';
            } else if (regra === 'prestacao') {
                campoIncid.value = municipioPrestacao;
                campoIncidIbge.value = document.getElementById('municipio_prestacao_ibge').value;
                campoIncidUf.value = document.getElementById('municipio_prestacao_uf').value;
            } else if (regra === 'tomador') {
                campoIncid.value = municipioTomador;
                campoIncidIbge.value = '';
                campoIncidUf.value = '';
            } else {
                const usaPrestacao = codigoIncideNoLocalPrestacao();
                campoIncid.value = usaPrestacao ? municipioPrestacao : (cidadeEmitente || municipioPrestacao);
                campoIncidIbge.value = usaPrestacao ? document.getElementById('municipio_prestacao_ibge').value : '';
                campoIncidUf.value = usaPrestacao ? document.getElementById('municipio_prestacao_uf').value : '';
            }

            const exigIss = document.getElementById('exigibilidade_iss').value;
            const issRetido = document.getElementById('iss_retido');
            const grupoSusp = document.getElementById('grupo_suspensao');

            if (exigIss !== '1') {
                issRetido.value = '1';
                issRetido.disabled = true;
            } else {
                issRetido.disabled = false;
            }

            grupoSusp.style.display = (exigIss === '6' || exigIss === '7') ? 'flex' : 'none';
            calcularTotal();
        }

        function calcularTotal() {
            const vBruto = parseFloat(document.getElementById('valor_servico').value) || 0;
            const exigIss = document.getElementById('exigibilidade_iss').value;
            const aliquotaIss = parseFloat(document.getElementById('aliquota_iss').value) || 0;
            const vDescIncond = parseFloat(document.getElementById('v_desc_incond').value) || 0;
            const vDescCond = parseFloat(document.getElementById('v_desc_cond').value) || 0;
            const vDR = parseFloat(document.getElementById('v_deducao_reducao').value) || 0;
            const baseIss = Math.max(0, vBruto - vDescIncond - vDR);
            const vIssApurado = exigIss === '1' ? (baseIss * (aliquotaIss / 100)) : 0;
            document.getElementById('iss_apurado').value = vIssApurado.toFixed(2);

            if (!isManual) {
                document.getElementById('ret_iss').value = (exigIss === '1' && document.getElementById('iss_retido').value === '2') ? vIssApurado.toFixed(2) : '0.00';
                document.getElementById('ret_pis').value = (vBruto * (aliquotas.pis / 100)).toFixed(2);
                document.getElementById('ret_cofins').value = (vBruto * (aliquotas.cofins / 100)).toFixed(2);
                document.getElementById('ret_ir').value = (vBruto * (aliquotas.ir / 100)).toFixed(2);
                document.getElementById('ret_csll').value = (vBruto * (aliquotas.csll / 100)).toFixed(2);
                document.getElementById('ret_inss').value = (vBruto * (aliquotas.inss / 100)).toFixed(2);
            }
            
            const rIss    = parseFloat(document.getElementById('ret_iss').value) || 0;
            const rIr     = parseFloat(document.getElementById('ret_ir').value) || 0;
            const rPis    = parseFloat(document.getElementById('ret_pis').value) || 0;
            const rCofins = parseFloat(document.getElementById('ret_cofins').value) || 0;
            const rCsll   = parseFloat(document.getElementById('ret_csll').value) || 0;
            const rInss   = parseFloat(document.getElementById('ret_inss').value) || 0;
            
            const vRetencoes = rIss + rIr + rPis + rCofins + rCsll + rInss;
            const vLiquido = vBruto - vDescIncond - vDescCond - vRetencoes;
            
            const display = document.getElementById('display_total');
            display.innerText = vLiquido.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
            display.style.color = vLiquido < 0 ? '#c62828' : 'var(--success-color, #2e7d32)';
        }

        // ==========================================
        // EMISSÃO E POLLING GATEWAY
        // ==========================================
        async function emitirNfse() {
            
            const exigIss = document.getElementById('exigibilidade_iss').value;
            const tpImunidade = document.getElementById('tp_imunidade').value;
        
            // Validação: imunidade requer tipo
            if (exigIss === '5' && !tpImunidade) {
                return mostrarModalAlerta("Dados Incompletos", 
                    "Selecione o Tipo de Imunidade para continuar.", "warning");
            }
            
            const vBruto = parseFloat(document.getElementById('valor_servico').value) || 0;
            
            const payload = {
                acao: 'emitir_nfse',
                cliente_id: document.getElementById('cliente_id').value,
                valor_servico: vBruto,
                codigo_servico: document.getElementById('codigo_servico').value,
                codigo_tributacao: document.getElementById('codigo_tributacao').value,
                codigo_tributacao_municipal: document.getElementById('codigo_tributacao_municipal').value,
                codigo_nbs: document.getElementById('codigo_nbs').value,
                exigibilidade_iss: document.getElementById('exigibilidade_iss').value,
                tp_imunidade: tpImunidade,
                numero_processo_susp: document.getElementById('numero_processo_susp').value,
                reg_esp_trib: document.getElementById('reg_esp_trib').value,
                municipio_prestacao: document.getElementById('municipio_prestacao').value,
                municipio_prestacao_ibge: document.getElementById('municipio_prestacao_ibge').value,
                municipio_prestacao_uf: document.getElementById('municipio_prestacao_uf').value,
                municipio_incidencia: document.getElementById('municipio_incidencia').value,
                municipio_incidencia_ibge: document.getElementById('municipio_incidencia_ibge').value,
                municipio_incidencia_uf: document.getElementById('municipio_incidencia_uf').value,
                regra_incidencia: document.getElementById('regra_incidencia').value,
                aliquota_iss: parseFloat(document.getElementById('aliquota_iss').value) || 0,
                iss_retido: document.getElementById('iss_retido').value,
                v_mat: parseFloat(document.getElementById('v_mat').value) || 0,
                v_subempreit: parseFloat(document.getElementById('v_subempreit').value) || 0,
                v_out_ded: parseFloat(document.getElementById('v_out_ded').value) || 0,
                v_deducao_reducao: parseFloat(document.getElementById('v_deducao_reducao').value) || 0,
                v_desc_incond: parseFloat(document.getElementById('v_desc_incond').value) || 0,
                v_desc_cond: parseFloat(document.getElementById('v_desc_cond').value) || 0,
                discriminacao: document.getElementById('discriminacao').value,
                forma_pgto: document.getElementById('forma_pgto').value,
                inf_comp_extra: document.getElementById('inf_comp_extra').value,
                ret_iss: parseFloat(document.getElementById('ret_iss').value) || 0,
                ret_ir: parseFloat(document.getElementById('ret_ir').value) || 0,
                ret_pis: parseFloat(document.getElementById('ret_pis').value) || 0,
                ret_cofins: parseFloat(document.getElementById('ret_cofins').value) || 0,
                ret_csll: parseFloat(document.getElementById('ret_csll').value) || 0,
                ret_inss: parseFloat(document.getElementById('ret_inss').value) || 0
            };

            if(!payload.cliente_id || vBruto <= 0 || !payload.codigo_servico || !payload.municipio_prestacao || !payload.municipio_incidencia || !payload.discriminacao) {
                return mostrarModalAlerta("Dados Incompletos", "Preencha Tomador, Município da Prestação, Município de Incidência, Código do Serviço, Valor e Discriminação.", "warning");
            }
            if (payload.exigibilidade_iss === '1' && (payload.aliquota_iss < 2 || payload.aliquota_iss > 5)) {
                return mostrarModalAlerta("Alíquota Inválida", "Para operação tributável, informe alíquota ISS entre 2% e 5%.", "warning");
            }
            if ((payload.exigibilidade_iss === '6' || payload.exigibilidade_iss === '7') && !payload.numero_processo_susp) {
                return mostrarModalAlerta("Dados Incompletos", "Informe o número do processo para ISS com exigibilidade suspensa.", "warning");
            }

            const btn = document.getElementById('btnEmitir');
            const rotuloOriginal = btn.innerText;
            btn.disabled = true; 
            btn.innerText = "ENVIANDO AO GATEWAY...";
            btn.style.background = "#e65100";

            try {
                const res = await fetch('emissao_nfse.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify(payload)
                });
                
                const j = await res.json();
                
                if (j.status === 'success') {
                    if (j.queue_id) {
                        iniciarPollingFila(j.queue_id, j.numero_rps);
                    } else {
                        mostrarModalAlerta("Sucesso", (j.message || "RPS enviado ao CPXB Gateway."), "success");
                        setTimeout(() => { window.location.href = 'financeiro.php'; }, 2000);
                    }
                } else {
                    mostrarModalAlerta("Falha na Solicitação", j.message, "error");
                    btn.disabled = false; 
                    btn.innerText = rotuloOriginal;
                    btn.style.background = "";
                }
            } catch(e) {
                mostrarModalAlerta("Erro de Rede", "Falha de comunicação com o CPXB Gateway. Verifique sua conexão.", "error");
                btn.disabled = false; 
                btn.innerText = "SOLICITAR NOVAMENTE";
                btn.style.background = "";
            }
        }

        function iniciarPollingFila(queueId, numeroNfse) {
            currentQueueId = queueId;
            const modal = document.getElementById('modalStatusFila');
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            modal.style.display = 'flex';
            iconContainer.innerHTML = '<div class="spinner"></div>';
            messageContainer.innerHTML = '<h3 style="color:var(--cpxb-blue, #1565c0)">Processando Emissão</h3><p style="color:var(--text-muted);">Aguardando processamento e resposta da SEFAZ...</p>';
            btnAcoes.innerHTML = '';

            filaInterval = setInterval(async () => {
                try {
                    const res = await fetch('emissao_nfse.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ acao: 'consultar_fila_gateway', queue_id: queueId })
                    });
                    
                    const result = await res.json();
                    
                    if (result.success && result.data) {
                        const fila = result.data;
                        
                        if (fila.status === 'erro' || fila.status === 'rejeitada' || (fila.status === 'pendente' && fila.ultimo_erro)) {
                            clearInterval(filaInterval);
                            exibirErroFila(fila.ultimo_erro || "Erro no processamento da nota.");
                        } 
                        else if (fila.status === 'concluido') {
                            clearInterval(filaInterval);
                            exibirSucessoFila();
                        }
                    }
                } catch (e) {
                    console.error("Aviso: Falha na tentativa de consulta da fila.", e);
                }
            }, 3000); 
        }

        function exibirErroFila(erroMessage) {
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            iconContainer.innerHTML = '<div style="font-size: 55px; line-height:1; margin-bottom:15px; color: var(--cpxb-pink, #d81b60);">⚠️</div>';
            messageContainer.innerHTML = `<h3 style="color:var(--cpxb-pink, #d81b60); margin-bottom:10px;">Rejeição Encontrada</h3><p style="color:#555; font-size:0.9rem;">${erroMessage}</p>`;
            
            btnAcoes.innerHTML = `
                <button class="btn-action" style="background:var(--cpxb-blue, #1565c0);" onclick="corrigirPendencias()">Corrigir Pendência e Tentar Novamente</button>
            `;
        }

        function exibirSucessoFila() {
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            iconContainer.innerHTML = '<div style="font-size: 55px; line-height:1; margin-bottom:15px; color: var(--success-color, #2e7d32);">✅</div>';
            messageContainer.innerHTML = `<h3 style="color:var(--success-color, #2e7d32); margin-bottom:10px;">NFS-e Autorizada!</h3><p style="color:#555;">Serviço emitido com sucesso.</p>`;
            
            btnAcoes.innerHTML = `<button class="btn-action" style="background:var(--success-color, #2e7d32);" onclick="window.location.href='financeiro.php'">Ir para Financeiro</button>`;
        }

        async function corrigirPendencias() {
            const btnAcao = document.querySelector('#statusAcoes button');
            if (btnAcao) {
                btnAcao.disabled = true;
                btnAcao.innerText = 'LIMPANDO REGISTROS...';
            }

            if (currentQueueId) {
                try {
                    await fetch('emissao_nfse.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ acao: 'remover_fila_gateway', queue_id: currentQueueId })
                    });
                } catch(e) { 
                    console.error("Falha ao limpar registros", e); 
                }
            }
            
            document.getElementById('modalStatusFila').style.display = 'none';
            
            const btnEmitir = document.getElementById('btnEmitir');
            if (btnEmitir) {
                btnEmitir.disabled = false;
                btnEmitir.innerText = "ASSINAR E TRANSMITIR DPS";
                btnEmitir.style.background = "";
            }
        }
        
        // Listener para exibir tpImunidade quando ISS = Imunidade
        document.getElementById('exigibilidade_iss').addEventListener('change', function() {
            const grupo = document.getElementById('grupo_imunidade');
            if (this.value === '5') {
                grupo.style.display = 'flex';
            } else {
                grupo.style.display = 'none';
                document.getElementById('tp_imunidade').value = '';
            }

            atualizarRegrasFiscais();
        });

        ['codigo_tributacao', 'codigo_servico', 'municipio_prestacao', 'aliquota_iss', 'iss_retido'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.addEventListener('change', atualizarRegrasFiscais);
        });

        atualizarRegrasFiscais();
    </script>
</body>
</html>