<?php
// Arquivo: /config/functions.php
// Biblioteca de funções globais e integração do core CPXB ERP

/**
 * Solicita a geração de uma cobrança (fatura) no Hub Financeiro CPXB.
 * O Hub se encarregará de comunicar com o gateway (Asaas) e devolver o Link de Pagamento.
 *
 * @param array $dados_empresa Array contendo id, razao_social, email, cnpj
 * @param float $valor Valor da cobrança
 * @param string $descricao Descrição que aparecerá no documento de cobrança
 * @return array Retorna o HTTP Code e o Body decodificado
 */
function solicitarCobrancaHub(array $dados_empresa, float $valor, string $descricao): array {
    
    // Validação de infraestrutura básica
    if (!defined('HUB_API_URL') || !defined('HUB_AUTH_TOKEN')) {
        error_log("CPXB ERP CRITICAL - Constantes de integração financeira não definidas.");
        return [
            'code' => 500,
            'body' => ['status' => 'error', 'msg' => 'Erro de configuração interna no módulo financeiro.']
        ];
    }

    // 1. Montagem do Payload com higienização estrita (Business Rules)
    $payload = [
        "prefixo"    => defined('SISTEMA_PREFIXO') ? SISTEMA_PREFIXO : 'CPXB',
        "oficina_id" => (int)($dados_empresa['id'] ?? 0),
        "nome"       => mb_strtoupper(trim($dados_empresa['razao_social'] ?? 'EMPRESA DESCONHECIDA'), 'UTF-8'),
        "email"      => strtolower(trim($dados_empresa['email'] ?? '')),
        "documento"  => preg_replace('/\D/', '', ($dados_empresa['cnpj'] ?? '')),
        "valor"      => round($valor, 2),
        "descricao"  => trim($descricao)
    ];

    $json_payload = json_encode($payload);

    // 2. Inicialização e Configuração do Canal cURL
    $ch = curl_init(HUB_API_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $json_payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: ' . HUB_AUTH_TOKEN,
        'User-Agent: CPXB-ERP-v2.6-Client'
    ]);

    // Timeout rigoroso: 15s para conexões externas
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    
    // Segurança SSL (Obrigatório em ambiente financeiro)
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $response   = curl_exec($ch);
    $http_code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    // 3. Tratamento de Falhas de Camada de Rede
    if ($response === false) {
        error_log("CPXB ERP API ERROR - Falha física cURL: " . $curl_error . " | Payload: " . $json_payload);
        return [
            'code' => 503,
            'body' => ['status' => 'error', 'msg' => 'O servidor financeiro está temporariamente inacessível.']
        ];
    }

    // 4. Parseamento Seguro do JSON (Prevenção contra retornos HTML de erro)
    $decoded_response = json_decode($response, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        error_log("CPXB ERP API ERROR - Resposta do Hub não é um JSON válido. HTTP Code: $http_code | Raw Response: " . substr($response, 0, 500));
        return [
            'code' => 500,
            'body' => ['status' => 'error', 'msg' => 'Resposta inválida do servidor financeiro.']
        ];
    }

    // Log de auditoria para sucesso/erro de negócio (Audit Trail)
    if ($http_code !== 200) {
        error_log("CPXB ERP API WARNING - Hub retornou erro: HTTP $http_code | Response: $response | Payload: $json_payload");
    }

    return [
        'code' => $http_code,
        'body' => $decoded_response
    ];
}

/**
 * Função utilitária para formatação de moeda brasileira
 */
function formatarMoeda($valor): string {
    return 'R$ ' . number_format((float)$valor, 2, ',', '.');
}

/**
 * Função para limpar caracteres não numéricos (CPFs, CNPJs, CEPs)
 */
function limparDocumento($string): string {
    return preg_replace('/\D/', '', $string);
}