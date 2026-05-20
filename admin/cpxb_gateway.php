<?php

if (!function_exists('cpxbGatewayUpper')) {
    function cpxbGatewayUpper(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        return function_exists('mb_strtoupper')
            ? mb_strtoupper($value, 'UTF-8')
            : strtoupper($value);
    }
}

if (!function_exists('cpxbGatewayDigits')) {
    function cpxbGatewayDigits(?string $value): string
    {
        return preg_replace('/\D/', '', (string)$value);
    }
}

if (!function_exists('cpxbGatewayMunicipioKey')) {
    function cpxbGatewayMunicipioKey(string $municipio): string
    {
        $municipio = cpxbGatewayUpper($municipio);
        $municipio = str_replace(['Á','À','Â','Ã','Ä','É','È','Ê','Ë','Í','Ì','Î','Ï','Ó','Ò','Ô','Õ','Ö','Ú','Ù','Û','Ü','Ç'], ['A','A','A','A','A','E','E','E','E','I','I','I','I','O','O','O','O','O','U','U','U','U','C'], $municipio);
        $municipio = preg_replace('/\s+/', ' ', trim($municipio));
        return $municipio;
    }
}

if (!function_exists('cpxbGatewayMunicipioIbge')) {
    function cpxbGatewayMunicipioIbge(string $municipio, string $uf): string
    {
        static $map = [
            'ES' => [
                'VILA VELHA' => '3205200',
                'VITORIA' => '3205309',
                'SERRA' => '3205002',
                'CARIACICA' => '3201308',
                'VIANA' => '3205101',
                'GUARAPARI' => '3202405',
                'FUNDÃO' => '3202207',
                'FUNDAO' => '3202207',
            ],
            'SP' => [
                'SAO PAULO' => '3550308',
            ],
            'RJ' => [
                'RIO DE JANEIRO' => '3304557',
            ],
            'MG' => [
                'BELO HORIZONTE' => '3106200',
            ],
            'SC' => [
                'SAO JOSE' => '4216602',
            ],
        ];

        $uf = strtoupper(trim($uf));
        $municipioKey = cpxbGatewayMunicipioKey($municipio);

        return $map[$uf][$municipioKey] ?? '';
    }
}

if (!function_exists('cpxbGatewayCurrentUserId')) {
    function cpxbGatewayCurrentUserId(): ?int
    {
        foreach (['sessao_usuario_id', 'usuario_id', 'user_id', 'id_usuario', 'id_user'] as $key) {
            if (isset($GLOBALS[$key]) && (int)$GLOBALS[$key] > 0) {
                return (int)$GLOBALS[$key];
            }
        }

        if (isset($_SESSION) && is_array($_SESSION)) {
            foreach (['sessao_usuario_id', 'usuario_id', 'user_id', 'id_usuario', 'id_user'] as $key) {
                if (isset($_SESSION[$key]) && (int)$_SESSION[$key] > 0) {
                    return (int)$_SESSION[$key];
                }
            }
        }

        return null;
    }
}

if (!function_exists('cpxbGatewayCurrentUserName')) {
    function cpxbGatewayCurrentUserName(): string
    {
        foreach (['sessao_usuario_nome', 'usuario_nome', 'user_name', 'nome_usuario', 'nome'] as $key) {
            if (!empty($GLOBALS[$key])) {
                return trim((string)$GLOBALS[$key]);
            }
        }

        if (isset($_SESSION) && is_array($_SESSION)) {
            foreach (['sessao_usuario_nome', 'usuario_nome', 'user_name', 'nome_usuario', 'nome'] as $key) {
                if (!empty($_SESSION[$key])) {
                    return trim((string)$_SESSION[$key]);
                }
            }
        }

        return '';
    }
}

if (!function_exists('cpxbGatewayResolveUserId')) {
    function cpxbGatewayResolveUserId(PDO $conn, int $empresaId, ?int $fallbackUserId = null): int
    {
        $currentUserId = cpxbGatewayCurrentUserId();
        if ($currentUserId !== null && $currentUserId > 0) {
            return $currentUserId;
        }

        if ($fallbackUserId !== null && $fallbackUserId > 0) {
            return $fallbackUserId;
        }

        $stmt = $conn->prepare("
            SELECT id
            FROM usuarios
            WHERE empresa_id = ?
            ORDER BY CASE WHEN status = 'ativo' THEN 0 ELSE 1 END, id ASC
            LIMIT 1
        ");
        $stmt->execute([$empresaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['id'])) {
            throw new Exception('Nao foi possivel identificar o usuario atual do ERP.');
        }

        return (int)$row['id'];
    }
}

if (!function_exists('cpxbGatewayTableHasColumn')) {
    function cpxbGatewayTableHasColumn(PDO $conn, string $table, string $column): bool
    {
        static $cache = [];

        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $stmt = $conn->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);

        return $cache[$key];
    }
}

if (!function_exists('cpxbGatewayFilterColumns')) {
    function cpxbGatewayFilterColumns(PDO $conn, string $table, array $data): array
    {
        $filtered = [];

        foreach ($data as $column => $value) {
            if (cpxbGatewayTableHasColumn($conn, $table, $column)) {
                $filtered[$column] = $value;
            }
        }

        return $filtered;
    }
}

if (!function_exists('cpxbGatewayInsertRow')) {
    function cpxbGatewayInsertRow(PDO $conn, string $table, array $data): int
    {
        $data = cpxbGatewayFilterColumns($conn, $table, $data);
        if ($data === []) {
            throw new Exception("Nenhuma coluna valida encontrada para inserir em {$table}.");
        }

        $columns = array_keys($data);
        $placeholders = array_fill(0, count($columns), '?');
        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', $placeholders)
        );

        $stmt = $conn->prepare($sql);
        $stmt->execute(array_values($data));

        return (int)$conn->lastInsertId();
    }
}

if (!function_exists('cpxbGatewayUpdateRow')) {
    function cpxbGatewayUpdateRow(PDO $conn, string $table, array $data, array $where): void
    {
        $data = cpxbGatewayFilterColumns($conn, $table, $data);
        if ($data === [] || $where === []) {
            return;
        }

        $set = [];
        $params = [];

        foreach ($data as $column => $value) {
            $set[] = "`{$column}` = ?";
            $params[] = $value;
        }

        $whereSql = [];
        foreach ($where as $column => $value) {
            $whereSql[] = "`{$column}` = ?";
            $params[] = $value;
        }

        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE %s',
            $table,
            implode(', ', $set),
            implode(' AND ', $whereSql)
        );

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
    }
}

if (!function_exists('cpxbGatewayLoadCredentials')) {
    function cpxbGatewayLoadCredentials(PDO $conn, int $empresaId): array
    {
        $stmt = $conn->prepare("
            SELECT *
            FROM credeciais_cpxb_gtw
            WHERE empresa_id = ? AND ativo = 1
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute([$empresaId]);
        $credentials = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$credentials) {
            throw new Exception('Credenciais do CPXB Gateway nao encontradas para esta empresa.');
        }

        foreach (['client_user', 'client_id', 'client_secret'] as $field) {
            if (empty($credentials[$field])) {
                throw new Exception("Campo obrigatorio ausente em credeciais_cpxb_gtw: {$field}.");
            }
        }

        return $credentials;
    }
}

if (!function_exists('cpxbGatewayBaseUrl')) {
    function cpxbGatewayBaseUrl(array $credentials): string
    {
        $baseUrl = trim((string)($credentials['gateway_base_url'] ?? ''));

        if ($baseUrl === '' && defined('CPXB_GATEWAY_BASE_URL')) {
            $baseUrl = trim((string)CPXB_GATEWAY_BASE_URL);
        }

        if ($baseUrl === '') {
            $baseUrl = 'https://emissor.cpxb.com.br';
        }

        return rtrim($baseUrl, '/');
    }
}

if (!function_exists('cpxbGatewayBuildUrl')) {
    function cpxbGatewayBuildUrl(string $baseUrl, string $endpoint): string
    {
        $baseUrl = rtrim($baseUrl, '/');
        $endpoint = ltrim($endpoint, '/');

        if (substr($baseUrl, -17) === '/public/index.php') {
            return $baseUrl . '?uri=' . rawurlencode($endpoint);
        }

        return $baseUrl . '/' . $endpoint;
    }
}

if (!function_exists('cpxbGatewayRequest')) {
    function cpxbGatewayRequest(string $method, string $url, array $payload = [], ?string $token = null, int $timeout = 45): array
    {
        if (!function_exists('curl_init')) {
            throw new Exception('A extensao cURL e obrigatoria para integrar com o CPXB Gateway.');
        }

        $ch = curl_init($url);
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
        ];

        if ($token !== null && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $raw = curl_exec($ch);

        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new Exception('Falha de comunicacao com o CPXB Gateway: ' . $error);
        }

        $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new Exception('Resposta invalida recebida do CPXB Gateway.');
        }
 

        //if ($statusCode >= 400 || (($decoded['success'] ?? null) === false)) {
        //    $message = $decoded['error']
        //        ?? $decoded['message']
        //        ?? ($decoded['data']['message'] ?? null)
        //        ?? 'Erro desconhecido ao comunicar com o CPXB Gateway.';

       //     throw new Exception($message);
       // }
       
       if ($statusCode >= 400 || (($decoded['success'] ?? null) === false) || (($decoded['status'] ?? '') === 'error')) {
            $message = $decoded['error']
                ?? $decoded['message']
                ?? $decoded['detail']
                ?? ($decoded['msg'] ?? null)
                ?? ($decoded['data']['message'] ?? null)
                ?? ($decoded['data']['detail'] ?? null)
                ?? ($decoded['data']['msg'] ?? null)
                ?? 'Erro desconhecido ao comunicar com o CPXB Gateway.';

            $detalhesExtras = [];
            foreach ([
                $decoded['msg'] ?? null,
                $decoded['detail'] ?? null,
                $decoded['data']['msg'] ?? null,
                $decoded['data']['detail'] ?? null,
            ] as $extra) {
                if (is_string($extra) && trim($extra) !== '' && trim($extra) !== trim($message)) {
                    $detalhesExtras[] = trim($extra);
                }
            }
            if (!empty($decoded['erros'])) {
                $detalhesExtras[] = json_encode($decoded['erros'], JSON_UNESCAPED_UNICODE);
            }

            if ($detalhesExtras === [] && is_string($raw) && trim($raw) !== '') {
                $detalhesExtras[] = 'raw=' . trim($raw);
            }

            if ($detalhesExtras !== []) {
                $message .= ' | Detalhes: ' . implode(' | ', array_unique($detalhesExtras));
            }

            throw new Exception($message);
        }

        return $decoded;
    }
}

if (!function_exists('cpxbGatewayAuthenticate')) {
    function cpxbGatewayAuthenticate(PDO $conn, int $empresaId): array
    {
        $credentials = cpxbGatewayLoadCredentials($conn, $empresaId);
        $baseUrl = cpxbGatewayBaseUrl($credentials);

        $response = cpxbGatewayRequest('POST', cpxbGatewayBuildUrl($baseUrl, 'auth'), [
            'client_user' => $credentials['client_user'],
            'client_id' => $credentials['client_id'],
            'client_secret' => $credentials['client_secret'],
        ], null, 20);

        $token = $response['data']['token'] ?? '';
        if ($token === '') {
            throw new Exception('Token nao retornado pelo CPXB Gateway.');
        }

        return [
            'token' => $token,
            'base_url' => $baseUrl,
            'credentials' => $credentials,
        ];
    }
}

if (!function_exists('cpxbGatewayEmitirVenda')) {
    function cpxbGatewayEmitirVenda(PDO $conn, int $empresaId, array $payload): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);
        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'emitir-nfe-venda'),
            $payload,
            $auth['token']
        );

        return [
            'base_url' => $auth['base_url'],
            'credentials' => $auth['credentials'],
            'data' => $response['data'] ?? [],
        ];
    }
}

if (!function_exists('cpxbGatewayEmitirServico')) {
    function cpxbGatewayEmitirServico(PDO $conn, int $empresaId, array $payload): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);
        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'emitir-nfe-servico'),
            $payload,
            $auth['token']
        );

        return [
            'base_url' => $auth['base_url'],
            'credentials' => $auth['credentials'],
            'data' => $response['data'] ?? [],
        ];
    }
}

if (!function_exists('cpxbGatewayBuildDestinatario')) {
    function cpxbGatewayBuildDestinatario(array $cliente, array $fallback = []): array
    {
        $documento = cpxbGatewayDigits($cliente['cpf_cnpj'] ?? $fallback['documento'] ?? '');
        $cidade = $cliente['cidade'] ?? $fallback['cidade'] ?? '';
        $estado = strtoupper(trim((string)($cliente['estado'] ?? $fallback['estado'] ?? 'ES')));

        return [
            'doc' => $documento,
            'tipo' => strlen($documento) === 11 ? 'CPF' : 'CNPJ',
            'nome' => cpxbGatewayUpper((string)($cliente['nome_razao_social'] ?? $fallback['nome'] ?? 'CONSUMIDOR FINAL')),
            'ie' => cpxbGatewayDigits((string)($cliente['rg_inscricao_estadual'] ?? $fallback['ie'] ?? '')),
            'email' => trim((string)($cliente['email'] ?? $fallback['email'] ?? '')),
            'endereco' => [
                'cep' => cpxbGatewayDigits((string)($cliente['cep'] ?? $fallback['cep'] ?? '')),
                'logradouro' => cpxbGatewayUpper((string)($cliente['rua'] ?? $fallback['rua'] ?? '')),
                'numero' => trim((string)($cliente['numero'] ?? $fallback['numero'] ?? '')) ?: 'S/N',
                'complemento' => cpxbGatewayUpper((string)($cliente['complemento'] ?? $fallback['complemento'] ?? '')),
                'bairro' => cpxbGatewayUpper((string)($cliente['bairro'] ?? $fallback['bairro'] ?? '')),
                'municipio' => cpxbGatewayUpper((string)$cidade),
                'municipio_ibge' => cpxbGatewayMunicipioIbge((string)$cidade, $estado),
                'uf' => $estado,
            ],
        ];
    }
}

if (!function_exists('cpxbGatewayMapFormaPagamento')) {
    function cpxbGatewayMapFormaPagamento(?string $forma): string
    {
        $forma = strtolower(trim((string)$forma));

        $map = [
            'dinheiro' => '01',
            'cheque' => '02',
            'credito' => '03',
            'cartao_credito' => '03',
            'debito' => '04',
            'cartao_debito' => '04',
            'boleto' => '15',
            'crediario' => '15',
            'prazo' => '15',
            'pix' => '17',
        ];

        return $map[$forma] ?? '99';
    }
}

if (!function_exists('cpxbGatewayConsultarProximosNumeros')) {
    function cpxbGatewayConsultarProximosNumeros(PDO $conn, int $empresaId, string $cnpj = ''): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);
        
        $payload = [];
        if ($cnpj !== '') {
            $payload['cnpj'] = cpxbGatewayDigits($cnpj);
        }

        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'consultar-proximos-numeros'),
            $payload,
            $auth['token']
        );

        // Retorna o array completo da resposta
        return $response;
    }
}

if (!function_exists('cpxbGatewayBaixarXmlSefaz')) {
    function cpxbGatewayBaixarXmlSefaz(PDO $conn, int $empresaId, string $chave, string $cnpjDestinatario): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);
        
        $payload = [
            'chave_acesso' => cpxbGatewayDigits($chave),
            'cnpj_destinatario' => cpxbGatewayDigits($cnpjDestinatario)
        ];

        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'baixar-xml-sefaz'),
            $payload,
            $auth['token'],
            60 // Aumentamos o timeout para 60s, pois a Sefaz Nacional pode ser lenta no DistDFe
        );

        return $response;
    }
}

if (!function_exists('cpxbGatewayIniciarImportacaoPortal')) {
    /**
     * Inicia o fluxo assistido (captcha) para capturar HTML da SEFAZ quando
     * o manifesto/distribuicao nao retornar XML imediatamente.
     *
     * @return array<string,mixed>
     */
    function cpxbGatewayIniciarImportacaoPortal(PDO $conn, int $empresaId, string $chaveAcesso): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);

        $payload = [
            'chave_acesso' => cpxbGatewayDigits($chaveAcesso),
        ];

        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'nfe-importar-portal/iniciar'),
            $payload,
            $auth['token'],
            60
        );

        return [
            'base_url' => $auth['base_url'],
            'token' => $auth['token'],
            'credentials' => $auth['credentials'],
            'data' => $response['data'] ?? [],
        ];
    }
}

if (!function_exists('cpxbGatewayFinalizarImportacaoPortal')) {
    /**
     * Envia o HTML capturado pela extensao para o endpoint de finalizacao no gateway.
     *
     * @return array<string,mixed>
     */
    function cpxbGatewayFinalizarImportacaoPortal(PDO $conn, int $empresaId, string $chaveAcesso, string $html): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);

        $payload = [
            'chave_acesso' => cpxbGatewayDigits($chaveAcesso),
            'html' => $html,
        ];

        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'nfe-importar-portal/finalizar'),
            $payload,
            $auth['token'],
            120
        );

        return [
            'base_url' => $auth['base_url'],
            'token' => $auth['token'],
            'credentials' => $auth['credentials'],
            'data' => $response['data'] ?? [],
        ];
    }
}

if (!function_exists('cpxbGatewayConsultaCompletaPortal')) {
    /**
     * Envia a sessao pos-captcha da consulta resumida para o gateway abrir
     * a consulta completa no servidor usando o certificado A1 do tenant.
     *
     * @return array<string,mixed>
     */
    function cpxbGatewayConsultaCompletaPortal(PDO $conn, int $empresaId, array $payload): array
    {
        $auth = cpxbGatewayAuthenticate($conn, $empresaId);

        $response = cpxbGatewayRequest(
            'POST',
            cpxbGatewayBuildUrl($auth['base_url'], 'nfe-importar-portal/consulta-completa'),
            $payload,
            $auth['token'],
            120
        );

        return [
            'base_url' => $auth['base_url'],
            'token' => $auth['token'],
            'credentials' => $auth['credentials'],
            'data' => $response['data'] ?? [],
        ];
    }
}
