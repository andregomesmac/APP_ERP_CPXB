<?php
// Arquivo: /admin/importar_xml.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';
require_once __DIR__ . '/cpxb_gateway.php';

// Bloqueio de acesso: Libera para Essencial (3) e Premium (2)
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: index.php");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

function cpxbParseNumeroDecimal($valor): float {
    $raw = trim((string)$valor);
    if ($raw === '') {
        return 0.0;
    }

    // Remove espacos, normaliza sinal e remove simbolos de moeda.
    $raw = preg_replace('/[^\d,.\-]/', '', $raw);
    if ($raw === '' || $raw === null) {
        return 0.0;
    }

    // Formato BR: 1.234,56 -> 1234.56
    if (strpos($raw, ',') !== false && strpos($raw, '.') !== false) {
        if (strrpos($raw, ',') > strrpos($raw, '.')) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        } else {
            $raw = str_replace(',', '', $raw);
        }
    } elseif (strpos($raw, ',') !== false) {
        $raw = str_replace(',', '.', $raw);
    }

    return is_numeric($raw) ? (float)$raw : 0.0;
}

// ==========================================
// FUNÇÃO AUXILIAR: LIMPEZA E LEITURA DO XML
// ==========================================
function parseXmlEConverterParaPrevia($xml_raw, $conn, $empresa_id) {
    libxml_use_internal_errors(true);
    libxml_disable_entity_loader(true);

    // Limpa namespaces
    $xml_raw = preg_replace('/xmlns[^=]*="[^"]*"/i', '', $xml_raw);
    $xml_raw = preg_replace('/(<\/?)(\w+):([^>]*>)/', '$1$3', $xml_raw);

    $xml = simplexml_load_string($xml_raw);

    if (!$xml) throw new Exception("O XML é inválido ou está corrompido.");

    $infNFe = $xml->xpath('//infNFe')[0] ?? null;
    if (!$infNFe) throw new Exception("Tag infNFe não localizada na estrutura do XML.");

    $chave = preg_replace('/\D/', '', (string)$infNFe->attributes()->Id);

    // Verifica Duplicidade para mostrar aviso na prévia
    $stmt_c = $conn->prepare("SELECT id FROM fornecedores_notas_entrada WHERE chave_acesso = ? AND empresa_id = ?");
    $stmt_c->execute([$chave, $empresa_id]);
    $ja_importada = $stmt_c->fetch() ? true : false;

    $emit = $infNFe->emit;
    $cnpjFornecedor = (string)$emit->CNPJ;
    $nomeFornecedor = (string)$emit->xNome;
    if ($cnpjFornecedor === '' && !empty((string)$emit->CPF)) {
        $cnpjFornecedor = (string)$emit->CPF;
    }
    if ($cnpjFornecedor === '' || $nomeFornecedor === '') {
        $destFallback = $infNFe->dest ?? null;
        if ($destFallback) {
            if ($cnpjFornecedor === '') {
                $cnpjFornecedor = (string)($destFallback->CNPJ ?: $destFallback->CPF);
            }
            if ($nomeFornecedor === '') {
                $nomeFornecedor = (string)$destFallback->xNome;
            }
        }
    }

    // Verifica se fornecedor já existe
    $stmt_f = $conn->prepare("SELECT id FROM fornecedores WHERE cpf_cnpj = ? AND empresa_id = ?");
    $stmt_f->execute([$cnpjFornecedor, $empresa_id]);
    $fornecedorExistente = $stmt_f->fetch() ? true : false;

    $itens = [];

    foreach ($infNFe->det as $det) {
        $p = $det->prod;
        $descricao = mb_strtoupper((string)$p->xProd, 'UTF-8');
        $ean = ((string)$p->cEAN !== 'SEM GTIN' && !empty((string)$p->cEAN)) ? (string)$p->cEAN : null;
        $ncm = (string)$p->NCM;
        $cfop = (string)$p->CFOP;
        $qtd = cpxbParseNumeroDecimal((string)$p->qCom);
        $unidade = (string)$p->uCom;
        $vUnitario = cpxbParseNumeroDecimal((string)$p->vUnCom);
        $vTotal = cpxbParseNumeroDecimal((string)$p->vProd);

        $produtoId = null;
        $produtoExistente = false;
        $matchTipo = 'nenhum';

        // 1ª tentativa: código de barras
        if (!empty($ean)) {
            $stmt_p = $conn->prepare("SELECT id FROM produtos WHERE empresa_id = ? AND codigo_barras = ?");
            $stmt_p->execute([$empresa_id, $ean]);
            $row = $stmt_p->fetch();
            if ($row) {
                $produtoId = $row['id'];
                $produtoExistente = true;
                $matchTipo = 'barcode';
            }
        }

        // 2ª tentativa: descrição
        if (!$produtoExistente) {
            $stmt_p2 = $conn->prepare("SELECT id FROM produtos WHERE empresa_id = ? AND descricao = ? LIMIT 1");
            $stmt_p2->execute([$empresa_id, $descricao]);
            $row2 = $stmt_p2->fetch();
            if ($row2) {
                $produtoId = $row2['id'];
                $produtoExistente = true;
                $matchTipo = 'descricao';
            }
        }

        $itens[] = [
            'descricao'        => $descricao,
            'ncm'              => $ncm,
            'cfop'             => $cfop,
            'qtd'              => $qtd,
            'unidade'          => $unidade,
            'v_unitario'       => $vUnitario,
            'v_total'          => $vTotal,
            'ean'              => $ean,
            'produto_id'       => $produtoId,
            'produto_existente'=> $produtoExistente,
            'match_tipo'       => $matchTipo
        ];
    }

    $valorTotal = cpxbParseNumeroDecimal((string)$infNFe->total->ICMSTot->vNF);
    if ($valorTotal <= 0 && !empty($itens)) {
        $valorTotal = array_reduce($itens, static function($carry, $item) {
            return $carry + (float)($item['v_total'] ?? 0);
        }, 0.0);
    }

    $dataEmissaoRaw = (string)$infNFe->ide->dhEmi;
    $dataEmissaoTs = $dataEmissaoRaw !== '' ? strtotime($dataEmissaoRaw) : false;
    $dataEmissao = $dataEmissaoTs ? date('d/m/Y', $dataEmissaoTs) : date('d/m/Y');

    return [
        'chave'               => $chave,
        'fornecedor_cnpj'     => $cnpjFornecedor,
        'fornecedor_nome'     => $nomeFornecedor,
        'fornecedor_existente'=> $fornecedorExistente,
        'valor_total'         => $valorTotal,
        'data_emissao'        => $dataEmissao,
        'itens'               => $itens,
        'ja_importada'        => $ja_importada
    ];
}

function htmlPareceConsultaCompleta(string $html, string $sourceUrl = ''): bool {
    if (trim($html) === '') {
        return false;
    }

    if (stripos($sourceUrl, 'consultaCompleta.aspx') !== false) {
        return true;
    }

    $low = function_exists('mb_strtolower')
        ? mb_strtolower($html, 'UTF-8')
        : strtolower($html);

    return (
        strpos($low, 'consulta nf-e completa') !== false
        || strpos($low, 'consulta nfe completa') !== false
        || strpos($low, 'dados gerais') !== false
    ) && strpos($html, 'conteudoDinamico') !== false;
}

function extrairXmlConsultaCompletaLocal(string $html, string $chaveAcesso): string {
    $extractorPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'engineFindNfe' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'NfeExtractor.php';
    if (!is_file($extractorPath)) {
        throw new Exception('Extrator local de NF-e nao encontrado para fallback da consulta completa.');
    }

    require_once $extractorPath;
    if (!class_exists('NfeExtractor')) {
        throw new Exception('Classe NfeExtractor nao disponivel para fallback da consulta completa.');
    }

    $xml = NfeExtractor::extrairDadosEGerarXml($html, $chaveAcesso);
    if (!is_string($xml) || trim($xml) === '') {
        throw new Exception('Extrator local retornou XML vazio.');
    }

    return $xml;
}

function previaIncompleta(array $dados): bool {
    $cnpj = preg_replace('/\D/', '', (string)($dados['fornecedor_cnpj'] ?? ''));
    $nome = trim((string)($dados['fornecedor_nome'] ?? ''));
    $itens = $dados['itens'] ?? [];
    $valorTotal = (float)($dados['valor_total'] ?? 0);

    if ($cnpj === '' || $nome === '') {
        return true;
    }
    if (!is_array($itens) || count($itens) === 0) {
        return true;
    }
    if ($valorTotal <= 0) {
        return true;
    }

    return false;
}

function notaJaImportada(PDO $conn, int $empresaId, string $chave): bool {
    $stmt = $conn->prepare("SELECT id FROM fornecedores_notas_entrada WHERE chave_acesso = ? AND empresa_id = ? LIMIT 1");
    $stmt->execute([$chave, $empresaId]);
    return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
}

function montarPreviaNotaJaImportada(PDO $conn, int $empresaId, string $chave, array $fallback = []): ?array {
    $stmt = $conn->prepare("
        SELECT fornecedor_id
        FROM fornecedores_notas_entrada
        WHERE chave_acesso = ? AND empresa_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$chave, $empresaId]);
    $nota = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$nota) {
        return null;
    }

    $fornCnpj = '';
    $fornNome = '';
    $fornId = (int)($nota['fornecedor_id'] ?? 0);

    if ($fornId > 0) {
        $stmtF = $conn->prepare("
            SELECT cpf_cnpj, nome_razao_social
            FROM fornecedores
            WHERE id = ? AND empresa_id = ?
            LIMIT 1
        ");
        $stmtF->execute([$fornId, $empresaId]);
        $forn = $stmtF->fetch(PDO::FETCH_ASSOC);

        if ($forn) {
            $fornCnpj = preg_replace('/\D/', '', (string)($forn['cpf_cnpj'] ?? ''));
            $fornNome = trim((string)($forn['nome_razao_social'] ?? ''));
        }
    }

    $itensFallback = $fallback['itens'] ?? [];
    if (!is_array($itensFallback)) {
        $itensFallback = [];
    }

    return [
        'chave'               => $chave,
        'fornecedor_cnpj'     => $fornCnpj !== '' ? $fornCnpj : preg_replace('/\D/', '', (string)($fallback['fornecedor_cnpj'] ?? '')),
        'fornecedor_nome'     => $fornNome !== '' ? $fornNome : (trim((string)($fallback['fornecedor_nome'] ?? '')) ?: 'FORNECEDOR JA CADASTRADO'),
        'fornecedor_existente'=> true,
        'valor_total'         => (float)($fallback['valor_total'] ?? 0),
        'data_emissao'        => (string)($fallback['data_emissao'] ?? date('d/m/Y')),
        'itens'               => $itensFallback,
        'ja_importada'        => true,
    ];
}

function cpxbOpcao3CertificadoEmpresa(PDO $conn, int $empresaId): array {
    $out = [
        'configurado' => false,
        'arquivo' => '',
        'arquivo_resolvido' => '',
        'arquivo_existe' => false,
        'senha_configurada' => false,
        'fingerprint_sha1' => '',
        'tamanho_bytes' => 0,
    ];

    $stmt = $conn->prepare("
        SELECT certificado_pfx_path, certificado_senha
        FROM configuracoes_fiscais
        WHERE empresa_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$empresaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return $out;
    }

    $arquivo = trim((string)($row['certificado_pfx_path'] ?? ''));
    $senha = trim((string)($row['certificado_senha'] ?? ''));
    $out['arquivo'] = $arquivo;
    $out['senha_configurada'] = ($senha !== '');

    if ($arquivo !== '') {
        $resolved = $arquivo;
        if (!preg_match('/^(?:[A-Za-z]:[\\\\\\/]|\\\\\\\\|\\/)/', $resolved)) {
            $resolved = rtrim(dirname(__DIR__), '\\/') . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolved), '\\/');
        }
        $out['arquivo_resolvido'] = $resolved;
        $out['arquivo_existe'] = is_file($resolved);
        if ($out['arquivo_existe']) {
            $sha = @sha1_file($resolved);
            $out['fingerprint_sha1'] = is_string($sha) ? strtolower($sha) : '';
            $size = @filesize($resolved);
            $out['tamanho_bytes'] = is_int($size) ? $size : 0;
        }
    }

    $out['configurado'] = ($out['arquivo'] !== '' && $out['senha_configurada']);
    return $out;
}

function cpxbOpcao3CertificadoPayloadEmpresa(PDO $conn, int $empresaId): array {
    $stmt = $conn->prepare("
        SELECT certificado_pfx_path, certificado_senha
        FROM configuracoes_fiscais
        WHERE empresa_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$empresaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new Exception('Certificado da empresa nao configurado para este tenant.');
    }

    $arquivo = trim((string)($row['certificado_pfx_path'] ?? ''));
    $senha = trim((string)($row['certificado_senha'] ?? ''));
    if ($arquivo === '' || $senha === '') {
        throw new Exception('Certificado da empresa incompleto (arquivo/senha).');
    }

    $resolved = $arquivo;
    if (!preg_match('/^(?:[A-Za-z]:[\\\\\\/]|\\\\\\\\|\\/)/', $resolved)) {
        $resolved = rtrim(dirname(__DIR__), '\\/') . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolved), '\\/');
    }
    if (!is_file($resolved)) {
        throw new Exception('Arquivo do certificado da empresa nao encontrado no servidor.');
    }

    $raw = @file_get_contents($resolved);
    if (!is_string($raw) || $raw === '') {
        throw new Exception('Nao foi possivel ler o arquivo de certificado da empresa.');
    }

    $ext = strtolower((string)pathinfo($resolved, PATHINFO_EXTENSION));
    if ($ext === '') {
        $ext = 'pfx';
    }

    $sha = @sha1_file($resolved);
    $fingerprint = is_string($sha) ? strtolower($sha) : '';

    return [
        'arquivo_nome' => basename($resolved),
        'arquivo_ext' => $ext,
        'cert_base64' => base64_encode($raw),
        'cert_password' => $senha,
        'fingerprint_sha1' => $fingerprint,
        'tamanho_bytes' => strlen($raw),
    ];
}

function cpxbPsSingleQuote(string $value): string {
    return str_replace("'", "''", $value);
}

function cpxbOpcao3CertificadoMetaFromPayload(array $certPayload): array {
    $base64 = (string)($certPayload['cert_base64'] ?? '');
    $password = (string)($certPayload['cert_password'] ?? '');
    $fallback = [
        'subject_cn' => '',
        'issuer_cn' => '',
        'thumbprint' => '',
    ];

    $raw = base64_decode($base64, true);
    if (!is_string($raw) || $raw === '') {
        return $fallback;
    }

    $certs = [];
    if (!function_exists('openssl_pkcs12_read')) {
        return $fallback;
    }
    if (!openssl_pkcs12_read($raw, $certs, $password) || empty($certs['cert'])) {
        return $fallback;
    }

    $pem = (string)$certs['cert'];
    $parsed = openssl_x509_parse($pem);
    if (!is_array($parsed)) {
        return $fallback;
    }

    $subjectCn = trim((string)($parsed['subject']['CN'] ?? ''));
    $issuerCn = trim((string)($parsed['issuer']['CN'] ?? ''));
    $clean = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/u', '', $pem);
    $der = base64_decode((string)$clean, true);
    if (!is_string($der) || $der === '') {
        return $fallback;
    }

    return [
        'subject_cn' => $subjectCn,
        'issuer_cn' => $issuerCn,
        'thumbprint' => strtoupper(sha1($der)),
    ];
}

function cpxbOpcao3SanitizarExtensionId(?string $value): string {
    $id = strtolower(trim((string)$value));
    if (!preg_match('/^[a-p]{32}$/', $id)) {
        return '';
    }
    return $id;
}

function cpxbOpcao3BuildWindowsInstallScript(array $certPayload, array $certMeta, string $extensionId): string {
    $base64 = cpxbPsSingleQuote((string)($certPayload['cert_base64'] ?? ''));
    $password = cpxbPsSingleQuote((string)($certPayload['cert_password'] ?? ''));
    $issuerCn = cpxbPsSingleQuote((string)($certMeta['issuer_cn'] ?? ''));
    $subjectCn = cpxbPsSingleQuote((string)($certMeta['subject_cn'] ?? ''));
    $thumbprint = cpxbPsSingleQuote(strtoupper((string)($certMeta['thumbprint'] ?? '')));
    $arquivoNome = cpxbPsSingleQuote((string)($certPayload['arquivo_nome'] ?? 'tenant_certificado.pfx'));
    $extId = cpxbPsSingleQuote($extensionId);
    $originPattern = 'https://[*.]nfe.fazenda.gov.br';
    $nativeHostName = 'com.cpxb.cert_runtime';

    $script = <<<'PS1'
# ==========================================
# CPXB - Instalador Unico Agent (1x por device)
# ==========================================
[CmdletBinding()]
param(
    [switch]$Elevated
)

$ErrorActionPreference = "Stop"
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

function Ensure-RegistryPath([string]$Path) {
    if (-not (Test-Path $Path)) {
        New-Item -Path $Path -Force | Out-Null
    }
}

function Ensure-Directory([string]$Path) {
    if (-not (Test-Path $Path)) {
        New-Item -ItemType Directory -Path $Path -Force | Out-Null
    }
}

$certBase64 = '__CERT_BASE64__'
$certPasswordPlain = '__CERT_PASSWORD__'
$expectedThumb = '__CERT_THUMB__'
$issuerCN = '__CERT_ISSUER__'
$subjectCN = '__CERT_SUBJECT__'
$originPattern = '__ORIGIN_PATTERN__'
$origFilename = '__CERT_FILENAME__'
$extensionId = '__EXTENSION_ID__'
$nativeHostName = '__NATIVE_HOST_NAME__'

$tmpPath = $null
$localAppData = $env:LOCALAPPDATA
if (-not $localAppData) {
    throw "LOCALAPPDATA nao definido no Windows."
}
$hostRoot = Join-Path $localAppData 'CPXB\NativeHost'
$hostManifestDir = Join-Path $localAppData 'Google\Chrome\NativeMessagingHosts'
$hostPs1 = Join-Path $hostRoot 'cpxb_native_host.ps1'
$hostCmd = Join-Path $hostRoot 'cpxb_native_host.cmd'
$hostState = Join-Path $hostRoot 'state.json'
$hostManifestFile = Join-Path $hostManifestDir ($nativeHostName + '.json')
$hostRegPath = "HKCU:\Software\Google\Chrome\NativeMessagingHosts\$nativeHostName"

try {
    if (-not $Elevated) {
        $currentIdentity = [Security.Principal.WindowsIdentity]::GetCurrent()
        $principal = New-Object Security.Principal.WindowsPrincipal($currentIdentity)
        $isAdmin = $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
        if (-not $isAdmin) {
            $psi = New-Object System.Diagnostics.ProcessStartInfo
            $psi.FileName = 'powershell.exe'
            $psi.Arguments = "-NoLogo -NoProfile -ExecutionPolicy Bypass -File `"$PSCommandPath`" -Elevated"
            $psi.Verb = 'runas'
            [System.Diagnostics.Process]::Start($psi) | Out-Null
            exit 0
        }
    }

    if ($extensionId -notmatch '^[a-p]{32}$') {
        throw "Extension ID invalido para registrar Native Messaging Host."
    }

    $certObj = $null
    if ($certBase64 -and $certPasswordPlain) {
        $tmpPath = Join-Path $env:TEMP ("cpxb_" + [Guid]::NewGuid().ToString("N") + "_" + $origFilename)
        [IO.File]::WriteAllBytes($tmpPath, [Convert]::FromBase64String($certBase64))

        $pwd = ConvertTo-SecureString -String $certPasswordPlain -AsPlainText -Force
        $already = $null
        if ($expectedThumb) {
            $already = Get-ChildItem -Path Cert:\CurrentUser\My -ErrorAction SilentlyContinue | Where-Object { $_.Thumbprint -eq $expectedThumb } | Select-Object -First 1
        }

        if ($already) {
            $certObj = $already
        } else {
            $imported = Import-PfxCertificate -FilePath $tmpPath -CertStoreLocation Cert:\CurrentUser\My -Password $pwd
            if ($imported) {
                $certObj = $imported | Select-Object -First 1
            }
        }

        if ($certObj) {
            if ($expectedThumb -eq '') {
                $expectedThumb = [string]$certObj.Thumbprint
            }
            if ($subjectCN -eq '') {
                $subjectRaw = [string]$certObj.Subject
                if ($subjectRaw -match '(?:^|,\s*)CN\s*=\s*([^,]+)') {
                    $subjectCN = $Matches[1].Trim()
                }
            }
            if ($issuerCN -eq '') {
                $issuerRaw = [string]$certObj.Issuer
                if ($issuerRaw -match '(?:^|,\s*)CN\s*=\s*([^,]+)') {
                    $issuerCN = $Matches[1].Trim()
                }
            }
        }

        $chromeBase = 'HKCU:\SOFTWARE\Policies\Google\Chrome'
        $autoPath = Join-Path $chromeBase 'AutoSelectCertificateForUrls'
        Ensure-RegistryPath $chromeBase
        Ensure-RegistryPath $autoPath

        $filter = @{}
        if ($issuerCN -ne '') {
            $filter['ISSUER'] = @{ CN = $issuerCN }
        }
        if ($subjectCN -ne '') {
            $filter['SUBJECT'] = @{ CN = $subjectCN }
        }

        $policyObj = @{
            pattern = $originPattern
            filter  = $filter
        }

        $policyJson = $policyObj | ConvertTo-Json -Depth 8 -Compress
        New-ItemProperty -Path $autoPath -Name '1' -PropertyType String -Value $policyJson -Force | Out-Null
        New-ItemProperty -Path $chromeBase -Name 'PromptOnMultipleMatchingCertificates' -PropertyType DWord -Value 0 -Force | Out-Null
    }

    Ensure-Directory $hostRoot
    Ensure-Directory $hostManifestDir

    $stateObj = @{
        thumbprint = $expectedThumb
        subject_cn = $subjectCN
        issuer_cn = $issuerCN
        origin_pattern = $originPattern
        updated_at = (Get-Date).ToString('s')
    }
    [IO.File]::WriteAllText($hostState, ($stateObj | ConvertTo-Json -Depth 8), [System.Text.Encoding]::UTF8)

    $hostScript = @"
[CmdletBinding()]
param()

\$ErrorActionPreference = "Stop"
[Console]::InputEncoding = [System.Text.Encoding]::UTF8
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

\$nativeHostName = "__NATIVE_HOST_NAME__"
\$nativeBase = "native://__NATIVE_HOST_NAME__"
\$statePath = "__HOST_STATE_PATH__"

function Ensure-RegistryPath([string]\$Path) {
    if (-not (Test-Path \$Path)) {
        New-Item -Path \$Path -Force | Out-Null
    }
}

function Load-State {
    if (-not (Test-Path \$statePath)) {
        return @{}
    }
    try {
        \$json = [IO.File]::ReadAllText(\$statePath, [System.Text.Encoding]::UTF8)
        if (-not \$json) { return @{} }
        \$obj = \$json | ConvertFrom-Json -Depth 20
        \$out = @{}
        if (\$obj -and \$obj.PSObject) {
            foreach (\$p in \$obj.PSObject.Properties) {
                \$out[\$p.Name] = \$p.Value
            }
        }
        return \$out
    } catch {
        return @{}
    }
}

function Save-State([hashtable]\$state) {
    \$dir = Split-Path -Parent \$statePath
    if (\$dir -and -not (Test-Path \$dir)) {
        New-Item -ItemType Directory -Path \$dir -Force | Out-Null
    }
    [IO.File]::WriteAllText(\$statePath, (\$state | ConvertTo-Json -Depth 20), [System.Text.Encoding]::UTF8)
}

function Extract-CN([string]\$dn) {
    if (-not \$dn) { return "" }
    if (\$dn -match '(?:^|,\s*)CN\s*=\s*([^,]+)') {
        return \$Matches[1].Trim()
    }
    return ""
}

function Get-CertByThumb([string]\$thumb) {
    if (-not \$thumb) { return \$null }
    return Get-ChildItem -Path Cert:\CurrentUser\My -ErrorAction SilentlyContinue | Where-Object { \$_.Thumbprint -eq \$thumb } | Select-Object -First 1
}

function Ensure-ChromePolicy([string]\$originPattern, [string]\$issuerCN, [string]\$subjectCN) {
    if (-not \$originPattern) {
        \$originPattern = 'https://[*.]nfe.fazenda.gov.br'
    }
    \$chromeBase = 'HKCU:\SOFTWARE\Policies\Google\Chrome'
    \$autoPath = Join-Path \$chromeBase 'AutoSelectCertificateForUrls'
    Ensure-RegistryPath \$chromeBase
    Ensure-RegistryPath \$autoPath

    \$filter = @{}
    if (\$issuerCN) {
        \$filter['ISSUER'] = @{ CN = \$issuerCN }
    }
    if (\$subjectCN) {
        \$filter['SUBJECT'] = @{ CN = \$subjectCN }
    }
    \$policyObj = @{
        pattern = \$originPattern
        filter = \$filter
    }
    \$policyJson = \$policyObj | ConvertTo-Json -Depth 8 -Compress
    New-ItemProperty -Path \$autoPath -Name '1' -PropertyType String -Value \$policyJson -Force | Out-Null
    New-ItemProperty -Path \$chromeBase -Name 'PromptOnMultipleMatchingCertificates' -PropertyType DWord -Value 0 -Force | Out-Null
    return \$policyJson
}

function Get-StatusPayload {
    \$state = Load-State
    \$thumb = [string](\$state['thumbprint'])
    \$originPattern = [string](\$state['origin_pattern'])
    if (-not \$originPattern) { \$originPattern = 'https://[*.]nfe.fazenda.gov.br' }
    \$cert = Get-CertByThumb \$thumb

    \$subjectCN = [string](\$state['subject_cn'])
    \$issuerCN = [string](\$state['issuer_cn'])
    if (\$cert) {
        if (-not \$subjectCN) { \$subjectCN = Extract-CN ([string]\$cert.Subject) }
        if (-not \$issuerCN) { \$issuerCN = Extract-CN ([string]\$cert.Issuer) }
        if (-not \$thumb) { \$thumb = [string]\$cert.Thumbprint }
    }

    \$autoSelect = \$false
    \$autoPath = 'HKCU:\SOFTWARE\Policies\Google\Chrome\AutoSelectCertificateForUrls'
    if (Test-Path \$autoPath) {
        try {
            \$item = Get-ItemProperty -Path \$autoPath -ErrorAction Stop
            \$raw = [string]\$item.'1'
            if (\$raw -and \$raw -match [Regex]::Escape(\$originPattern)) {
                \$autoSelect = \$true
            } elseif (\$raw) {
                \$autoSelect = \$true
            }
        } catch {
            \$autoSelect = \$false
        }
    }

    return @{
        status = 'success'
        certificado = @{
            thumbprint = \$thumb
            subject_cn = \$subjectCN
            issuer_cn = \$issuerCN
            auto_select_configurado = \$autoSelect
            modo_manual = \$false
            origin_pattern = \$originPattern
        }
    }
}

function Activate-Certificate([hashtable]\$payload) {
    \$certBase64 = [string](\$payload['cert_base64'])
    \$certPassword = [string](\$payload['cert_password'])
    \$certFilename = [string](\$payload['cert_filename'])
    \$originPattern = [string](\$payload['origin_pattern'])
    if (-not \$originPattern) { \$originPattern = 'https://[*.]nfe.fazenda.gov.br' }
    if (-not \$certFilename) { \$certFilename = 'tenant-cert.pfx' }
    if (-not \$certBase64 -or -not \$certPassword) {
        throw "Payload do certificado incompleto para ativacao."
    }

    \$tmp = Join-Path \$env:TEMP ("cpxb_native_" + [Guid]::NewGuid().ToString("N") + "_" + \$certFilename)
    try {
        [IO.File]::WriteAllBytes(\$tmp, [Convert]::FromBase64String(\$certBase64))
        \$pwd = ConvertTo-SecureString -String \$certPassword -AsPlainText -Force
        \$imported = Import-PfxCertificate -FilePath \$tmp -CertStoreLocation Cert:\CurrentUser\My -Password \$pwd
        \$certObj = \$imported | Select-Object -First 1
        if (-not \$certObj) {
            throw "Falha ao importar certificado no repositório CurrentUser\\My."
        }

        \$thumb = [string]\$certObj.Thumbprint
        \$subjectCN = Extract-CN ([string]\$certObj.Subject)
        \$issuerCN = Extract-CN ([string]\$certObj.Issuer)
        \$policyJson = Ensure-ChromePolicy \$originPattern \$issuerCN \$subjectCN

        \$state = @{
            thumbprint = \$thumb
            subject_cn = \$subjectCN
            issuer_cn = \$issuerCN
            origin_pattern = \$originPattern
            updated_at = (Get-Date).ToString('s')
        }
        Save-State \$state

        return @{
            status = 'success'
            certificado = @{
                thumbprint = \$thumb
                subject_cn = \$subjectCN
                issuer_cn = \$issuerCN
                auto_select_configurado = \$true
                modo_manual = \$false
                origin_pattern = \$originPattern
            }
            policy_json = \$policyJson
        }
    } finally {
        if (Test-Path \$tmp) {
            Remove-Item -LiteralPath \$tmp -Force -ErrorAction SilentlyContinue
        }
    }
}

function Request-Policy([hashtable]\$payload) {
    \$scope = [string](\$payload['scope'])
    \$state = Load-State
    \$originPattern = [string](\$payload['origin_pattern'])
    if (-not \$originPattern) {
        \$originPattern = [string](\$state['origin_pattern'])
    }
    if (-not \$originPattern) { \$originPattern = 'https://[*.]nfe.fazenda.gov.br' }

    \$issuerCN = [string](\$state['issuer_cn'])
    \$subjectCN = [string](\$state['subject_cn'])
    \$thumb = [string](\$state['thumbprint'])

    \$cert = Get-CertByThumb \$thumb
    if (\$cert) {
        if (-not \$subjectCN) { \$subjectCN = Extract-CN ([string]\$cert.Subject) }
        if (-not \$issuerCN) { \$issuerCN = Extract-CN ([string]\$cert.Issuer) }
    }

    \$policyJson = Ensure-ChromePolicy \$originPattern \$issuerCN \$subjectCN
    \$state['issuer_cn'] = \$issuerCN
    \$state['subject_cn'] = \$subjectCN
    \$state['origin_pattern'] = \$originPattern
    \$state['updated_at'] = (Get-Date).ToString('s')
    Save-State \$state

    return @{
        status = 'success'
        scope = if (\$scope) { \$scope } else { 'HKCU' }
        policy_json = \$policyJson
    }
}

function Deactivate-Certificate {
    \$chromeBase = 'HKCU:\SOFTWARE\Policies\Google\Chrome'
    \$autoPath = Join-Path \$chromeBase 'AutoSelectCertificateForUrls'
    if (Test-Path \$autoPath) {
        Remove-Item -Path \$autoPath -Recurse -Force -ErrorAction SilentlyContinue
    }
    if (Test-Path \$statePath) {
        Remove-Item -LiteralPath \$statePath -Force -ErrorAction SilentlyContinue
    }
    return @{
        status = 'success'
        message = 'Certificado local desativado.'
    }
}

function Read-NativeMessage([System.IO.Stream]\$stream) {
    \$lengthBytes = New-Object byte[] 4
    \$read = \$stream.Read(\$lengthBytes, 0, 4)
    if (\$read -ne 4) {
        return \$null
    }
    \$length = [BitConverter]::ToInt32(\$lengthBytes, 0)
    if (\$length -le 0 -or \$length -gt 10485760) {
        return \$null
    }
    \$buffer = New-Object byte[] \$length
    \$offset = 0
    while (\$offset -lt \$length) {
        \$n = \$stream.Read(\$buffer, \$offset, \$length - \$offset)
        if (\$n -le 0) {
            return \$null
        }
        \$offset += \$n
    }
    \$json = [System.Text.Encoding]::UTF8.GetString(\$buffer)
    try {
        return \$json | ConvertFrom-Json -Depth 50
    } catch {
        return \$null
    }
}

function Write-NativeMessage([System.IO.Stream]\$stream, [object]\$obj) {
    \$json = \$obj | ConvertTo-Json -Depth 50 -Compress
    \$bytes = [System.Text.Encoding]::UTF8.GetBytes(\$json)
    \$length = [BitConverter]::GetBytes([int]\$bytes.Length)
    \$stream.Write(\$length, 0, 4)
    \$stream.Write(\$bytes, 0, \$bytes.Length)
    \$stream.Flush()
}

\$inputStream = [Console]::OpenStandardInput()
\$outputStream = [Console]::OpenStandardOutput()

while (\$true) {
    \$msg = Read-NativeMessage \$inputStream
    if (\$null -eq \$msg) {
        break
    }

    try {
        \$op = [string]\$msg.op
        \$payload = @{}
        if (\$msg.payload -and \$msg.payload.PSObject) {
            foreach (\$p in \$msg.payload.PSObject.Properties) {
                \$payload[\$p.Name] = \$p.Value
            }
        }

        if (-not \$op) {
            throw "Operacao nao informada."
        }

        switch (\$op.ToLowerInvariant()) {
            'descobrir' {
                \$out = @{
                    base = \$nativeBase
                    status = Get-StatusPayload
                }
                Write-NativeMessage \$outputStream @{ ok = \$true; data = \$out }
            }
            'status' {
                \$out = @{
                    base = \$nativeBase
                    status = Get-StatusPayload
                }
                Write-NativeMessage \$outputStream @{ ok = \$true; data = \$out }
            }
            'ativar' {
                \$ativacao = Activate-Certificate \$payload
                \$out = @{
                    base = \$nativeBase
                    ativacao = \$ativacao
                }
                Write-NativeMessage \$outputStream @{ ok = \$true; data = \$out }
            }
            'policy' {
                \$policy = Request-Policy \$payload
                \$out = @{
                    base = \$nativeBase
                    policy = \$policy
                }
                Write-NativeMessage \$outputStream @{ ok = \$true; data = \$out }
            }
            'desativar' {
                \$desativacao = Deactivate-Certificate
                \$out = @{
                    base = \$nativeBase
                    desativacao = \$desativacao
                }
                Write-NativeMessage \$outputStream @{ ok = \$true; data = \$out }
            }
            default {
                throw "Operacao nao suportada: \$op"
            }
        }
    } catch {
        Write-NativeMessage \$outputStream @{
            ok = \$false
            error = [string]\$_.Exception.Message
        }
    }
}
"@

    $hostScript = $hostScript.Replace('__NATIVE_HOST_NAME__', $nativeHostName)
    $hostScript = $hostScript.Replace('__HOST_STATE_PATH__', $hostState.Replace('"', '""'))
    [IO.File]::WriteAllText($hostPs1, $hostScript, [System.Text.Encoding]::UTF8)

    $hostCmdBody = "@echo off`r`n""%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe"" -NoLogo -NoProfile -ExecutionPolicy Bypass -File ""%~dp0cpxb_native_host.ps1"""
    [IO.File]::WriteAllText($hostCmd, $hostCmdBody, [System.Text.Encoding]::ASCII)

    $manifest = @{
        name = $nativeHostName
        description = 'CPXB Native Host para certificado A1'
        path = $hostCmd
        type = 'stdio'
        allowed_origins = @("chrome-extension://$extensionId/")
    }
    [IO.File]::WriteAllText($hostManifestFile, ($manifest | ConvertTo-Json -Depth 8), [System.Text.Encoding]::UTF8)

    Ensure-RegistryPath $hostRegPath
    Set-Item -Path $hostRegPath -Value $hostManifestFile -Force

    Write-Host "CPXB_OK: CPXB Agent instalado com sucesso neste dispositivo."
    Write-Host "Feche e reabra o Google Chrome antes de consultar NF-e novamente."
    Start-Sleep -Seconds 2
    exit 0
}
catch {
    Write-Host ("CPXB_ERRO: " + $_.Exception.Message)
    Start-Sleep -Seconds 2
    exit 1
}
finally {
    if ($tmpPath -and (Test-Path $tmpPath)) {
        Remove-Item -LiteralPath $tmpPath -Force -ErrorAction SilentlyContinue
    }
}
PS1;

    $script = str_replace('__CERT_BASE64__', $base64, $script);
    $script = str_replace('__CERT_PASSWORD__', $password, $script);
    $script = str_replace('__CERT_ISSUER__', $issuerCn, $script);
    $script = str_replace('__CERT_SUBJECT__', $subjectCn, $script);
    $script = str_replace('__CERT_THUMB__', $thumbprint, $script);
    $script = str_replace('__ORIGIN_PATTERN__', cpxbPsSingleQuote($originPattern), $script);
    $script = str_replace('__CERT_FILENAME__', $arquivoNome, $script);
    $script = str_replace('__EXTENSION_ID__', $extId, $script);
    $script = str_replace('__NATIVE_HOST_NAME__', cpxbPsSingleQuote($nativeHostName), $script);

    return $script;
}

function cpxbOpcao3GarantirTabelaConsentimento(PDO $conn): void {
    $sql = "
        CREATE TABLE IF NOT EXISTS integracao_certificado_dispositivos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            empresa_id INT NOT NULL,
            usuario_id INT NOT NULL,
            device_hash CHAR(64) NOT NULL,
            device_nome VARCHAR(160) DEFAULT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            ip_origem VARCHAR(64) DEFAULT NULL,
            consentido TINYINT(1) NOT NULL DEFAULT 1,
            consentido_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revogado_em DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_integracao_cert_device (empresa_id, usuario_id, device_hash),
            KEY idx_integracao_cert_device (empresa_id, device_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";
    $conn->exec($sql);
}

function cpxbOpcao3HashDeviceId(string $deviceId): string {
    $deviceId = trim($deviceId);
    if ($deviceId === '') {
        return '';
    }
    return hash('sha256', $deviceId);
}

function cpxbOpcao3ConsentSessionToken(int $empresaId, int $usuarioId, string $deviceHash): string {
    return hash('sha256', implode('|', [
        'cpxb_opcao3',
        (string)$empresaId,
        (string)$usuarioId,
        strtolower(trim($deviceHash)),
    ]));
}

function cpxbOpcao3RegistrarConsentimentoSessao(int $empresaId, int $usuarioId, string $deviceHash): void {
    if ($empresaId <= 0 || $usuarioId <= 0 || trim($deviceHash) === '') {
        return;
    }
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return;
    }
    if (!isset($_SESSION['cpxb_consent_cert_dispositivo']) || !is_array($_SESSION['cpxb_consent_cert_dispositivo'])) {
        $_SESSION['cpxb_consent_cert_dispositivo'] = [];
    }
    $token = cpxbOpcao3ConsentSessionToken($empresaId, $usuarioId, $deviceHash);
    $_SESSION['cpxb_consent_cert_dispositivo'][$token] = time();
}

function cpxbOpcao3ConsentimentoSessaoAtivo(int $empresaId, int $usuarioId, string $deviceHash): bool {
    if ($empresaId <= 0 || $usuarioId <= 0 || trim($deviceHash) === '') {
        return false;
    }
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return false;
    }
    $bucket = $_SESSION['cpxb_consent_cert_dispositivo'] ?? null;
    if (!is_array($bucket)) {
        return false;
    }
    $token = cpxbOpcao3ConsentSessionToken($empresaId, $usuarioId, $deviceHash);
    if (!isset($bucket[$token])) {
        return false;
    }
    $ts = (int)$bucket[$token];
    if ($ts <= 0 || (time() - $ts) > 86400) {
        unset($_SESSION['cpxb_consent_cert_dispositivo'][$token]);
        return false;
    }
    return true;
}

function cpxbOpcao3LerConsentimento(PDO $conn, int $empresaId, int $usuarioId, string $deviceHash): array {
    if ($deviceHash === '' || $usuarioId <= 0) {
        return ['consentido' => false, 'consentido_em' => null];
    }

    $stmt = $conn->prepare("
        SELECT consentido, consentido_em
        FROM integracao_certificado_dispositivos
        WHERE empresa_id = ? AND usuario_id = ? AND device_hash = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $usuarioId, $deviceHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return ['consentido' => false, 'consentido_em' => null];
    }

    return [
        'consentido' => ((int)($row['consentido'] ?? 0) === 1),
        'consentido_em' => $row['consentido_em'] ?? null,
    ];
}

function cpxbOpcao3RegistrarConsentimento(
    PDO $conn,
    int $empresaId,
    int $usuarioId,
    string $deviceHash,
    string $deviceNome,
    string $userAgent,
    string $ipOrigem
): void {
    if ($deviceHash === '' || $usuarioId <= 0) {
        return;
    }

    $stmt = $conn->prepare("
        INSERT INTO integracao_certificado_dispositivos
            (empresa_id, usuario_id, device_hash, device_nome, user_agent, ip_origem, consentido, consentido_em, revogado_em)
        VALUES
            (?, ?, ?, ?, ?, ?, 1, NOW(), NULL)
        ON DUPLICATE KEY UPDATE
            consentido = VALUES(consentido),
            consentido_em = NOW(),
            revogado_em = NULL,
            device_nome = VALUES(device_nome),
            user_agent = VALUES(user_agent),
            ip_origem = VALUES(ip_origem),
            updated_at = NOW()
    ");
    $stmt->execute([
        $empresaId,
        $usuarioId,
        $deviceHash,
        substr($deviceNome, 0, 160),
        substr($userAgent, 0, 255),
        substr($ipOrigem, 0, 64),
    ]);
}

// ==========================================
// PROCESSAMENTO API REST (AJAX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ini_set('display_errors', 0);
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if (!$err) return;
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (!in_array((int)$err['type'], $fatalTypes, true)) return;
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }
        echo json_encode([
            'status'  => 'error_gateway',
            'message' => 'Falha fatal no processamento da importacao.',
            'debug'   => [
                'type'   => (int)$err['type'],
                'file'   => basename((string)$err['file']),
                'line'   => (int)$err['line'],
                'detail' => (string)$err['message'],
            ],
        ]);
    });

    $isJson = strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;

    if ($isJson) {
        $data = json_decode(file_get_contents('php://input'), true);
        $acao = $data['acao'] ?? '';
    } else {
        $acao = $_POST['acao'] ?? '';
    }

    try {
        // ---------------------------------------------------------
        // AÇÃO: PRÉVIA VIA UPLOAD DE ARQUIVO
        // ---------------------------------------------------------
        if ($acao === 'previa_upload' && isset($_FILES['arquivo_xml'])) {
            if ($_FILES['arquivo_xml']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception("Erro no envio do arquivo.");
            }
            $xml_raw = file_get_contents($_FILES['arquivo_xml']['tmp_name']);
            $dados = parseXmlEConverterParaPrevia($xml_raw, $conn, $sessao_empresa_id);

            echo json_encode(['status' => 'success', 'dados' => $dados, 'xml_base64' => base64_encode($xml_raw)]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO: PRÉVIA VIA CHAVE DE ACESSO (DOWNLOAD SEFAZ)
        // ---------------------------------------------------------
        if ($acao === 'previa_chave') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');

            if (strlen($chave_acesso) !== 44) {
                throw new Exception("LOCAL_VALIDATION:Chave de acesso invalida. A chave deve conter 44 digitos.");
            }

            $stmt_emp = $conn->prepare("SELECT cpf_cnpj FROM empresas WHERE id = ?");
            $stmt_emp->execute([$sessao_empresa_id]);
            $cnpjDaConta = $stmt_emp->fetchColumn();

            if (empty($cnpjDaConta)) throw new Exception("LOCAL_VALIDATION:CNPJ da empresa nao localizado.");

            $gatewayResp = cpxbGatewayBaixarXmlSefaz($conn, $sessao_empresa_id, $chave_acesso, $cnpjDaConta);
            $xmlString = (string)($gatewayResp['data']['xml_string'] ?? '');

            if ($xmlString !== '') {
                $dados = parseXmlEConverterParaPrevia($xmlString, $conn, $sessao_empresa_id);
                echo json_encode(['status' => 'success', 'dados' => $dados, 'xml_base64' => base64_encode($xmlString)]);
                exit();
            }

            throw new Exception("LOCAL_VALIDATION:Manifestacao realizada, mas o XML nao ficou disponivel de imediato. Use a Opcao 3: Consulta Direta de NFe.");
        }

        // ---------------------------------------------------------
        // AÇÃO: CONSULTA DIRETA (CAPTCHA + EXTENSÃO)
        // ---------------------------------------------------------
        if ($acao === 'consulta_direta_chave') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');
            if (strlen($chave_acesso) !== 44) {
                throw new Exception("LOCAL_VALIDATION:Chave de acesso invalida. A chave deve conter 44 digitos.");
            }

            $portalResp = cpxbGatewayIniciarImportacaoPortal($conn, $sessao_empresa_id, $chave_acesso);
            $portalData = $portalResp['data'] ?? [];

            echo json_encode([
                'status'  => 'pending_captcha_direta',
                'fluxo'   => 'opcao3',
                'message' => 'Consulta direta iniciada. Resolva o captcha para concluir a captura.',
                'captcha' => [
                    'popup_url'       => (string)($portalData['popup_url'] ?? ''),
                    'session_id'      => (string)($portalData['session_id'] ?? ''),
                    'chave_acesso'    => $chave_acesso,
                    'auth_token'      => (string)($portalResp['token'] ?? ''),
                    'api_base'        => rtrim((string)($portalResp['base_url'] ?? ''), '/'),
                    'tenant_id'       => $portalData['tenant_id'] ?? null,
                    'tenant_cnpj_id'  => $portalData['tenant_cnpj_id'] ?? null,
                    'certificado'     => $portalData['certificado'] ?? null,
                    'finalizar_path'  => '/nfe-importar-portal/finalizar',
                    'finalizar_url'   => cpxbGatewayBuildUrl((string)($portalResp['base_url'] ?? ''), 'nfe-importar-portal/finalizar'),
                ],
            ]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO: PRÉ-CHECK DE DEPENDÊNCIAS (OPÇÃO 3)
        // ---------------------------------------------------------
        if ($acao === 'opcao3_verificar_dependencias') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');
            if (strlen($chave_acesso) !== 44) {
                throw new Exception("LOCAL_VALIDATION:Chave de acesso invalida. A chave deve conter 44 digitos.");
            }

            $extensaoOk = !empty($data['extensao_ok']);
            $consentirCertificado = !empty($data['consentir_certificado']);
            $deviceId = trim((string)($data['device_id'] ?? ''));
            $deviceNome = trim((string)($data['device_name'] ?? ''));
            $deviceHash = cpxbOpcao3HashDeviceId($deviceId);
            $ipOrigem = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $userAgent = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');

            $extensaoDownloadUrl = '';
            if (defined('CPXB_EXTENSAO_CHROME_STORE_URL')) {
                $extensaoDownloadUrl = trim((string)CPXB_EXTENSAO_CHROME_STORE_URL);
            }
            if ($extensaoDownloadUrl === '') {
                $extensaoDownloadUrl = 'https://chromewebstore.google.com/';
            }

            $certificado = cpxbOpcao3CertificadoEmpresa($conn, (int)$sessao_empresa_id);
            $usuarioId = (int)(cpxbGatewayCurrentUserId() ?? 0);
            if ($usuarioId <= 0) {
                try {
                    $usuarioId = (int)cpxbGatewayResolveUserId($conn, (int)$sessao_empresa_id, null);
                } catch (\Throwable $_resolveUserErr) {
                    $usuarioId = 0;
                }
            }
            $consentimentoLido = ['consentido' => false, 'consentido_em' => null];
            $consentimentoPersistido = false;

            try {
                cpxbOpcao3GarantirTabelaConsentimento($conn);
                if ($consentirCertificado && $certificado['configurado'] && $usuarioId > 0) {
                    cpxbOpcao3RegistrarConsentimento(
                        $conn,
                        (int)$sessao_empresa_id,
                        $usuarioId,
                        $deviceHash,
                        $deviceNome,
                        $userAgent,
                        $ipOrigem
                    );
                    $consentimentoPersistido = true;
                }
                $consentimentoLido = cpxbOpcao3LerConsentimento(
                    $conn,
                    (int)$sessao_empresa_id,
                    $usuarioId,
                    $deviceHash
                );
            } catch (Throwable $consentErr) {
                // Não bloqueia o fluxo se a tabela de consentimento não puder ser criada/lida.
                $consentimentoLido = ['consentido' => (bool)$consentirCertificado, 'consentido_em' => null];
            }

            $consentimentoAtivo = (bool)($consentimentoLido['consentido'] ?? false);
            if (!$consentimentoAtivo && $consentirCertificado) {
                // Fallback quando não foi possível persistir no banco.
                $consentimentoAtivo = true;
            }
            if ($consentimentoAtivo && $usuarioId > 0 && $deviceHash !== '') {
                cpxbOpcao3RegistrarConsentimentoSessao((int)$sessao_empresa_id, $usuarioId, $deviceHash);
            }

            $pendencias = [];
            if (!$extensaoOk) {
                $pendencias[] = [
                    'codigo' => 'extensao',
                    'titulo' => 'Extensão CPXB NFe Extrator não detectada',
                    'descricao' => 'Instale/ative a extensão no Chrome para abrir a janela assistida da SEFAZ.',
                    'download_url' => $extensaoDownloadUrl,
                    'acao' => 'download_extensao',
                ];
            }

            if (!$certificado['configurado']) {
                $pendencias[] = [
                    'codigo' => 'certificado_tenant',
                    'titulo' => 'Certificado da empresa não configurado',
                    'descricao' => 'Configure o certificado A1 (arquivo e senha) da empresa logada antes de usar a Consulta Direta.',
                ];
            } elseif (!$certificado['arquivo_existe']) {
                $pendencias[] = [
                    'codigo' => 'certificado_arquivo',
                    'titulo' => 'Arquivo do certificado não encontrado',
                    'descricao' => 'O caminho do certificado está salvo, mas o arquivo não foi localizado no servidor do ERP.',
                ];
            } elseif (!$consentimentoAtivo) {
                $pendencias[] = [
                    'codigo' => 'consentimento_lgpd',
                    'titulo' => 'Autorização LGPD do dispositivo pendente',
                    'descricao' => 'Antes de continuar, é necessário autorizar o uso do certificado da empresa neste dispositivo.',
                    'requer_checkbox' => true,
                    'consentimento_texto' => 'Autorizo o uso e a instalacao local do certificado digital da minha empresa neste dispositivo para consultas de NF-e na SEFAZ, conforme os termos da LGPD.',
                ];
            }

            echo json_encode([
                'status' => empty($pendencias) ? 'success' : 'pendencias',
                'message' => empty($pendencias)
                    ? 'Dependências validadas para iniciar a Consulta Direta.'
                    : 'Foram encontradas pendências para iniciar a Consulta Direta.',
                'dependencias' => [
                    'empresa_id' => (int)$sessao_empresa_id,
                    'usuario_id' => $usuarioId,
                    'extensao_ok' => $extensaoOk,
                    'extensao_download_url' => $extensaoDownloadUrl,
                    'helper_local_candidates' => [
                        'http://127.0.0.1:8000',
                        'http://localhost:8000',
                    ],
                    'certificado' => $certificado,
                    'consentimento' => [
                        'device_hash' => $deviceHash !== '' ? $deviceHash : null,
                        'ativo' => $consentimentoAtivo,
                        'persistido_nesta_requisicao' => $consentimentoPersistido,
                        'consentido_em' => $consentimentoLido['consentido_em'] ?? null,
                    ],
                ],
                'pendencias' => $pendencias,
            ]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO: ENTREGA SEGURA DO CERTIFICADO PARA INSTALAÇÃO LOCAL
        // ---------------------------------------------------------
        if ($acao === 'opcao3_payload_certificado_dispositivo') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');
            if (strlen($chave_acesso) !== 44) {
                throw new Exception("LOCAL_VALIDATION:Chave de acesso invalida. A chave deve conter 44 digitos.");
            }

            $usuarioId = (int)(cpxbGatewayCurrentUserId() ?? 0);
            if ($usuarioId <= 0) {
                try {
                    $usuarioId = (int)cpxbGatewayResolveUserId($conn, (int)$sessao_empresa_id, null);
                } catch (\Throwable $_resolveUserErr) {
                    $usuarioId = 0;
                }
            }
            if ($usuarioId <= 0) {
                throw new Exception("LOCAL_VALIDATION:Nao foi possivel identificar o usuario logado para autorizacao do certificado.");
            }

            $deviceId = trim((string)($data['device_id'] ?? ''));
            $deviceHash = cpxbOpcao3HashDeviceId($deviceId);
            if ($deviceHash === '') {
                throw new Exception("LOCAL_VALIDATION:Dispositivo invalido para autorizacao do certificado.");
            }

            $consentAtivo = cpxbOpcao3ConsentimentoSessaoAtivo((int)$sessao_empresa_id, $usuarioId, $deviceHash);
            try {
                cpxbOpcao3GarantirTabelaConsentimento($conn);
                $consent = cpxbOpcao3LerConsentimento(
                    $conn,
                    (int)$sessao_empresa_id,
                    $usuarioId,
                    $deviceHash
                );
                if (!empty($consent['consentido'])) {
                    $consentAtivo = true;
                }
            } catch (\Throwable $_consentErr) {
                // Mantem fallback por sessao quando nao houver permissao de DDL no banco.
            }

            if (!$consentAtivo) {
                throw new Exception("LOCAL_VALIDATION:Autorizacao LGPD do dispositivo pendente. Marque a autorizacao para continuar.");
            }

            $cert = cpxbOpcao3CertificadoPayloadEmpresa($conn, (int)$sessao_empresa_id);
            $helperCandidates = [];
            foreach ([
                'http://127.0.0.1:8000',
                'http://localhost:8000',
            ] as $candidate) {
                $helperCandidates[] = rtrim($candidate, '/');
            }

            echo json_encode([
                'status' => 'success',
                'message' => 'Payload de certificado preparado para instalacao local no dispositivo.',
                'certificado_device' => [
                    'origin_pattern' => 'https://[*.]nfe.fazenda.gov.br',
                    'arquivo_nome' => $cert['arquivo_nome'],
                    'arquivo_ext' => $cert['arquivo_ext'],
                    'cert_base64' => $cert['cert_base64'],
                    'cert_password' => $cert['cert_password'],
                    'fingerprint_sha1' => $cert['fingerprint_sha1'],
                    'tamanho_bytes' => (int)$cert['tamanho_bytes'],
                    'helper_candidates' => $helperCandidates,
                ],
            ]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO: GERAR SCRIPT POWERSHELL DE INSTALAÇÃO LOCAL (WINDOWS)
        // ---------------------------------------------------------
        if ($acao === 'opcao3_script_instalacao_windows') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');
            if (strlen($chave_acesso) !== 44) {
                throw new Exception("LOCAL_VALIDATION:Chave de acesso invalida. A chave deve conter 44 digitos.");
            }

            $extensionId = cpxbOpcao3SanitizarExtensionId((string)($data['extension_id'] ?? ''));
            if ($extensionId === '') {
                throw new Exception("LOCAL_VALIDATION:Extensao CPXB nao identificada para gerar o instalador do Agent.");
            }

            $usuarioId = (int)(cpxbGatewayCurrentUserId() ?? 0);
            if ($usuarioId <= 0) {
                try {
                    $usuarioId = (int)cpxbGatewayResolveUserId($conn, (int)$sessao_empresa_id, null);
                } catch (\Throwable $_resolveUserErr) {
                    $usuarioId = 0;
                }
            }
            if ($usuarioId <= 0) {
                throw new Exception("LOCAL_VALIDATION:Nao foi possivel identificar o usuario logado para gerar o instalador do Agent.");
            }

            $deviceId = trim((string)($data['device_id'] ?? ''));
            $deviceHash = cpxbOpcao3HashDeviceId($deviceId);
            if ($deviceHash === '') {
                throw new Exception("LOCAL_VALIDATION:Dispositivo invalido para autorizacao do certificado.");
            }

            $consentAtivo = cpxbOpcao3ConsentimentoSessaoAtivo((int)$sessao_empresa_id, $usuarioId, $deviceHash);
            try {
                cpxbOpcao3GarantirTabelaConsentimento($conn);
                $consent = cpxbOpcao3LerConsentimento(
                    $conn,
                    (int)$sessao_empresa_id,
                    $usuarioId,
                    $deviceHash
                );
                if (!empty($consent['consentido'])) {
                    $consentAtivo = true;
                }
            } catch (\Throwable $_consentErr) {
                // Mantem fallback por sessao quando nao houver permissao de DDL no banco.
            }

            if (!$consentAtivo) {
                throw new Exception("LOCAL_VALIDATION:Autorizacao LGPD do dispositivo pendente. Marque a autorizacao para continuar.");
            }

            $certPayload = [
                'cert_base64' => '',
                'cert_password' => '',
                'arquivo_nome' => 'tenant_certificado.pfx',
            ];
            $certMeta = [
                'issuer_cn' => '',
                'subject_cn' => '',
                'thumbprint' => '',
            ];
            $script = cpxbOpcao3BuildWindowsInstallScript($certPayload, $certMeta, $extensionId);
            $filename = 'CPXB_Instalar_Agent_' . date('Ymd_His') . '.ps1';

            echo json_encode([
                'status' => 'success',
                'message' => 'Instalador do CPXB Agent gerado com sucesso.',
                'script_base64' => base64_encode($script),
                'script_filename' => $filename,
                'certificado' => [
                    'fingerprint_sha1' => (string)($certPayload['fingerprint_sha1'] ?? ''),
                    'thumbprint' => (string)($certMeta['thumbprint'] ?? ''),
                    'subject_cn' => (string)($certMeta['subject_cn'] ?? ''),
                    'issuer_cn' => (string)($certMeta['issuer_cn'] ?? ''),
                ],
            ]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO LEGADA DESATIVADA: fallback por manifestacao
        // ---------------------------------------------------------
        if ($acao === 'consulta_servidor_certificado_chave') {
            throw new Exception("LOCAL_VALIDATION:Fluxo desativado na Opcao 3. Use apenas consulta portal (resumida/completa) sem fallback de manifestacao.");
        }

        // ---------------------------------------------------------
        // AÇÃO: CONSULTA COMPLETA NO SERVIDOR COM SESSÃO DO CAPTCHA
        // ---------------------------------------------------------
        if ($acao === 'consulta_completa_servidor_portal') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');
            if (strlen($chave_acesso) !== 44) {
                throw new Exception("LOCAL_VALIDATION:Chave de acesso invalida. A chave deve conter 44 digitos.");
            }

            $sourceUrl = (string)($data['source_url'] ?? '');
            $htmlRecebido = (string)($data['html'] ?? '');
            if (htmlPareceConsultaCompleta($htmlRecebido, $sourceUrl)) {
                try {
                    $xmlLocal = extrairXmlConsultaCompletaLocal($htmlRecebido, $chave_acesso);
                    $dadosLocal = parseXmlEConverterParaPrevia($xmlLocal, $conn, $sessao_empresa_id);
                    if (!previaIncompleta($dadosLocal)) {
                        echo json_encode([
                            'status' => 'success',
                            'dados' => $dadosLocal,
                            'xml_base64' => base64_encode($xmlLocal),
                            'origem' => 'consulta_completa_local',
                        ]);
                        exit();
                    }
                } catch (\Throwable $_localCompletaErro) {
                    // Continua com a consulta completa no servidor quando o fallback local nao for suficiente.
                }
            }
            $htmlCheck = function_exists('mb_strtolower')
                ? mb_strtolower($htmlRecebido, 'UTF-8')
                : strtolower($htmlRecebido);
            $notaCanceladaSolicitada = !empty($data['nota_cancelada']);
            $permitirConsultaCompleta = !empty($data['permitir_consulta_completa']);
            $flagCompletaNormal = strtolower((string)(getenv('CPXB_PERMITIR_CONSULTA_COMPLETA_NORMAL') ?: '0'));
            $permitirCompletaNormalGlobal = in_array($flagCompletaNormal, ['1', 'true', 'yes', 'on'], true);
            $resumoNormalVisivel = stripos($sourceUrl, 'consultaResumo.aspx') !== false
                && trim($htmlRecebido) !== ''
                && strpos($htmlCheck, 'cancelad') === false
                && strpos($htmlCheck, 'denegad') === false
                && strpos($htmlRecebido, '***') === false;
            $notaCanceladaPorHtml = strpos($htmlCheck, 'cancelad') !== false || strpos($htmlCheck, 'denegad') !== false;
            $permitidoAbrirCompleta = $notaCanceladaSolicitada || $notaCanceladaPorHtml || ($permitirConsultaCompleta && $permitirCompletaNormalGlobal);

            // Antes de forcar a consulta completa, tenta aproveitar o proprio resumo atual.
            if (stripos($sourceUrl, 'consultaResumo.aspx') !== false && trim($htmlRecebido) !== '') {
                try {
                    $portalRespResumo = cpxbGatewayFinalizarImportacaoPortal($conn, $sessao_empresa_id, $chave_acesso, $htmlRecebido);
                    $xmlResumoDireto = (string)($portalRespResumo['data']['xml'] ?? '');
                    if ($xmlResumoDireto !== '') {
                        $dadosResumoDireto = parseXmlEConverterParaPrevia($xmlResumoDireto, $conn, $sessao_empresa_id);
                        if (!previaIncompleta($dadosResumoDireto)) {
                            echo json_encode([
                                'status' => 'success',
                                'dados' => $dadosResumoDireto,
                                'xml_base64' => base64_encode($xmlResumoDireto),
                                'origem' => 'consulta_resumo_direto',
                            ]);
                            exit();
                        }
                    }
                } catch (\Throwable $_resumoDiretoErro) {
                    // segue para estrategia de completa
                }
            }

            if (!$permitidoAbrirCompleta) {
                try {
                    $portalResp = cpxbGatewayFinalizarImportacaoPortal($conn, $sessao_empresa_id, $chave_acesso, $htmlRecebido);
                    $xmlResumo = (string)($portalResp['data']['xml'] ?? '');
                    if ($xmlResumo !== '') {
                        $dadosResumo = parseXmlEConverterParaPrevia($xmlResumo, $conn, $sessao_empresa_id);
                        if (!previaIncompleta($dadosResumo)) {
                            echo json_encode([
                                'status' => 'success',
                                'dados' => $dadosResumo,
                                'xml_base64' => base64_encode($xmlResumo),
                                'origem' => 'consulta_resumo_normal',
                            ]);
                            exit();
                        }
                    }
                } catch (\Throwable $_resumoNormalError) {
                    // Sem permissao explicita, nao segue para consulta completa no servidor.
                }

                throw new Exception("LOCAL_VALIDATION:Consulta completa bloqueada para NF-e normal. Este caminho so e permitido para NF-e cancelada/denegada (ou por flag global).");
            }

            if ($resumoNormalVisivel) {
                try {
                    $portalResp = cpxbGatewayFinalizarImportacaoPortal($conn, $sessao_empresa_id, $chave_acesso, $htmlRecebido);
                    $xmlResumo = (string)($portalResp['data']['xml'] ?? '');
                    if ($xmlResumo !== '') {
                        $dadosResumo = parseXmlEConverterParaPrevia($xmlResumo, $conn, $sessao_empresa_id);
                        if (!previaIncompleta($dadosResumo)) {
                            echo json_encode([
                                'status' => 'success',
                                'dados' => $dadosResumo,
                                'xml_base64' => base64_encode($xmlResumo),
                                'origem' => 'consulta_resumo_normal',
                            ]);
                            exit();
                        }
                    }
                } catch (\Throwable $_resumoNormalError) {
                    // Se o resumo nao for suficiente, segue para consulta completa no servidor.
                }
            }

            $payloadGateway = [
                'chave_acesso' => $chave_acesso,
                'source_url' => $sourceUrl,
                'html' => $htmlRecebido,
                'form_action' => (string)($data['form_action'] ?? ''),
                'form_method' => (string)($data['form_method'] ?? 'POST'),
                'form_fields' => is_array($data['form_fields'] ?? null) ? $data['form_fields'] : [],
                'cookies' => is_array($data['cookies'] ?? null) ? $data['cookies'] : [],
                'cookie_header' => (string)($data['cookie_header'] ?? ''),
            ];

            try {
                $gatewayResp = cpxbGatewayConsultaCompletaPortal($conn, $sessao_empresa_id, $payloadGateway);
                $xmlString = (string)($gatewayResp['data']['xml'] ?? '');
            } catch (\Throwable $eCompletaGateway) {
                $msgErr = (string)$eCompletaGateway->getMessage();
                $msgErrLow = function_exists('mb_strtolower')
                    ? mb_strtolower($msgErr, 'UTF-8')
                    : strtolower($msgErr);

                if (
                    strpos($msgErrLow, 'captcha') !== false
                    || strpos($msgErrLow, 'consultarecaptcha') !== false
                    || strpos($msgErrLow, 'pagina de captcha') !== false
                ) {
                    echo json_encode([
                        'status' => 'captcha_no_servidor',
                        'message' => 'A SEFAZ exigiu captcha novamente na consulta completa do servidor. Continuando com a sessao da janela para nova tentativa automatica.',
                    ]);
                    exit();
                }

                throw $eCompletaGateway;
            }

            if ($xmlString === '') {
                throw new Exception("LOCAL_VALIDATION:A consulta completa pelo servidor nao retornou XML.");
            }

            $dados = parseXmlEConverterParaPrevia($xmlString, $conn, $sessao_empresa_id);
            echo json_encode([
                'status' => 'success',
                'dados' => $dados,
                'xml_base64' => base64_encode($xmlString),
                'origem' => 'consulta_completa_servidor',
            ]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO: FINALIZAR DIRETO COM HTML EXTRAÍDO PELA EXTENSÃO
        // ---------------------------------------------------------
        if ($acao === 'finalizar_html_direto') {
            $chave_acesso = preg_replace('/\D/', '', $data['chave_acesso'] ?? '');
            $html = (string)($data['html'] ?? '');
            $sourceUrl = (string)($data['source_url'] ?? '');
            $notaCancelada = !empty($data['nota_cancelada']);
            if (!$notaCancelada && $html !== '') {
                $htmlCheck = function_exists('mb_strtolower')
                    ? mb_strtolower($html, 'UTF-8')
                    : strtolower($html);
                if (
                    strpos($htmlCheck, 'cancelad') !== false
                    || strpos($htmlCheck, 'denegad') !== false
                    || strpos($htmlCheck, 'rejei') !== false
                ) {
                    $notaCancelada = true;
                }
            }
            if (strlen($chave_acesso) !== 44 || trim($html) === '') {
                throw new Exception("LOCAL_VALIDATION:Payload invalido para finalizar captura da consulta direta.");
            }
            $jaImportadaBanco = notaJaImportada($conn, $sessao_empresa_id, $chave_acesso);
            $xmlString = '';
            $dados = [];
            $erroGateway = null;

            try {
                $portalResp = cpxbGatewayFinalizarImportacaoPortal($conn, $sessao_empresa_id, $chave_acesso, $html);
                $xmlString = (string)($portalResp['data']['xml'] ?? '');
                if ($xmlString !== '') {
                    $dados = parseXmlEConverterParaPrevia($xmlString, $conn, $sessao_empresa_id);
                }
            } catch (\Throwable $e) {
                $erroGateway = $e;
            }

            $precisaFallbackLocal = (
                $xmlString === ''
                || !is_array($dados)
                || $dados === []
                || previaIncompleta($dados)
            ) && htmlPareceConsultaCompleta($html, $sourceUrl);

            if ($precisaFallbackLocal) {
                try {
                    $xmlLocal = extrairXmlConsultaCompletaLocal($html, $chave_acesso);
                    $dadosLocal = parseXmlEConverterParaPrevia($xmlLocal, $conn, $sessao_empresa_id);
                    if (!previaIncompleta($dadosLocal)) {
                        $xmlString = $xmlLocal;
                        $dados = $dadosLocal;
                    } else {
                        $dados = $dadosLocal;
                    }
                } catch (\Throwable $_localErr) {
                    // Mantem o comportamento abaixo (ja importada / cancelada / incompleta).
                }
            }

            if (($xmlString === '' || !is_array($dados) || $dados === []) && $erroGateway instanceof \Throwable) {
                throw new Exception($erroGateway->getMessage());
            }

            // Opcao 3: sem fallback de manifestacao/DistDFe.
            // O fluxo deve permanecer 100% via consulta portal (resumo/completa).

            if (previaIncompleta($dados)) {
                if ($jaImportadaBanco || !empty($dados['ja_importada'])) {
                    $dadosMinimos = montarPreviaNotaJaImportada($conn, $sessao_empresa_id, $chave_acesso, $dados);
                    if ($dadosMinimos) {
                        $dados = $dadosMinimos;
                    } else {
                        throw new Exception("LOCAL_VALIDATION:Esta nota fiscal ja consta na base de dados. Importacao bloqueada.");
                    }
                } else if ($notaCancelada) {
                    if (stripos($sourceUrl, 'consultaCompleta.aspx') !== false || stripos($sourceUrl, 'consultaResumo.aspx') !== false) {
                        echo json_encode([
                            'status' => 'aguardando_consulta_completa',
                            'message' => 'NF-e cancelada detectada. Aguardando consolidacao da consulta completa...',
                        ]);
                        exit();
                    }
                    throw new Exception("LOCAL_VALIDATION:NF-e cancelada no SEFAZ. A consulta publica retornou dados mascarados e a importacao nao pode prosseguir.");
                } else {
                    throw new Exception("LOCAL_VALIDATION:A consulta retornou dados incompletos da NF-e. Tente novamente em instantes.");
                }
            }

            echo json_encode(['status' => 'success', 'dados' => $dados, 'xml_base64' => base64_encode($xmlString)]);
            exit();
        }

        // ---------------------------------------------------------
        // AÇÃO: FINALIZAR IMPORTAÇÃO (SALVAR NO BD)
        // ---------------------------------------------------------
        if ($acao === 'finalizar_importacao') {
            $xml_raw = base64_decode($data['xml_base64'] ?? '');
            if (!$xml_raw) throw new Exception("Dados do XML perdidos na transação.");

            $itensSelecionados = $data['itens_selecionados'] ?? [];
            if (empty($itensSelecionados)) throw new Exception("Nenhum item selecionado para processar.");

            $precos_venda = $data['precos_venda'] ?? [];

            libxml_use_internal_errors(true);
            libxml_disable_entity_loader(true);
            $xml_raw = preg_replace('/xmlns[^=]*="[^"]*"/i', '', $xml_raw);
            $xml_raw = preg_replace('/(<\/?)(\w+):([^>]*>)/', '$1$3', $xml_raw);
            $xml = simplexml_load_string($xml_raw);

            $infNFe = $xml->xpath('//infNFe')[0] ?? null;
            if (!$infNFe) throw new Exception("Tag NFe não localizada.");

            $conn->beginTransaction();

            // 1. Trava de Duplicidade Oficial
            $chave = preg_replace('/\D/', '', (string)$infNFe->attributes()->Id);
            $stmt_c = $conn->prepare("SELECT id FROM fornecedores_notas_entrada WHERE chave_acesso = ? AND empresa_id = ?");
            $stmt_c->execute([$chave, $sessao_empresa_id]);
            if ($stmt_c->fetch()) throw new Exception("LOCAL_VALIDATION:Esta nota fiscal (Chave: {$chave}) já consta na base de dados do sistema.");

            // 2. Fornecedor
            $emit = $infNFe->emit;
            $cnpj = (string)$emit->CNPJ;
            $stmt_f = $conn->prepare("SELECT id FROM fornecedores WHERE cpf_cnpj = ? AND empresa_id = ?");
            $stmt_f->execute([$cnpj, $sessao_empresa_id]);
            $forn_id = $stmt_f->fetchColumn();

            if (!$forn_id) {
                $sql_forn = "INSERT INTO fornecedores (empresa_id, tipo_pessoa, cpf_cnpj, nome_razao_social) VALUES (?, 'J', ?, ?)";
                $conn->prepare($sql_forn)->execute([$sessao_empresa_id, $cnpj, (string)$emit->xNome]);
                $forn_id = $conn->lastInsertId();
            }

            // 3. ITENS - processa apenas os índices selecionados
            $detList = $infNFe->det;
            $index = 0;
            $idsProcessar = array_flip($itensSelecionados);

            foreach ($detList as $det) {
                if (!isset($idsProcessar[$index])) {
                    $index++;
                    continue;
                }

                $p = $det->prod;
                $imposto = $det->imposto;

                $desc       = mb_strtoupper((string)$p->xProd, 'UTF-8');
                $ean        = ((string)$p->cEAN !== 'SEM GTIN' && !empty((string)$p->cEAN)) ? (string)$p->cEAN : null;
                $unidade    = (string)$p->uCom;
                $cfop       = (string)$p->CFOP;
                $ncm        = (string)$p->NCM;
                $cest       = (string)$p->CEST ?? null;
                $qtd        = (float)$p->qCom;
                $v_unitario = (float)$p->vUnCom;

                $preco_venda = isset($precos_venda[$index]) ? (float)$precos_venda[$index] : ($v_unitario * 1.3);

                $icms_node = $imposto->xpath('.//ICMS/*')[0] ?? null;
                $origem    = $icms_node ? (string)$icms_node->orig : '0';
                $cst_csosn = $icms_node ? ((string)$icms_node->CST ?: (string)$icms_node->CSOSN) : '000';

                $prod_db = null;
                if (!empty($ean)) {
                    $stmt_p = $conn->prepare("SELECT id FROM produtos WHERE empresa_id = ? AND codigo_barras = ?");
                    $stmt_p->execute([$sessao_empresa_id, $ean]);
                    $prod_db = $stmt_p->fetch();
                }
                if (!$prod_db) {
                    $stmt_p2 = $conn->prepare("SELECT id FROM produtos WHERE empresa_id = ? AND descricao = ? LIMIT 1");
                    $stmt_p2->execute([$sessao_empresa_id, $desc]);
                    $prod_db = $stmt_p2->fetch();
                }

                if ($prod_db) {
                    $sql_upd = "UPDATE produtos SET estoque_atual = estoque_atual + ?, preco_custo = ? WHERE id = ?";
                    $conn->prepare($sql_upd)->execute([$qtd, $v_unitario, $prod_db['id']]);
                } else {
                    $sql_ins = "INSERT INTO produtos (
                        empresa_id, descricao, codigo_barras, unidade_medida,
                        preco_custo, preco_venda, estoque_atual, ncm,
                        cest, cfop_padrao, origem, cst_csosn,
                        aliquota_icms, aliquota_pis, aliquota_cofins, estoque_minimo
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0)";

                    $conn->prepare($sql_ins)->execute([
                        $sessao_empresa_id, $desc, $ean, $unidade, $v_unitario, $preco_venda,
                        $qtd, $ncm, $cest, $cfop, $origem, $cst_csosn
                    ]);
                }
                $index++;
            }

            // 4. GATILHO FINANCEIRO
            $valor_total_nota = (float)$infNFe->total->ICMSTot->vNF;
            $vencimento = date('Y-m-d', strtotime('+30 days'));
            $sql_fin = "INSERT INTO financeiro_contas (empresa_id, tipo, descricao, valor, data_vencimento, origem, vinculo_id) VALUES (?, 'pagar', ?, ?, ?, 'nfe_entrada', ?)";
            $conn->prepare($sql_fin)->execute([$sessao_empresa_id, "COMPRA NFE #".(string)$infNFe->ide->nNF, $valor_total_nota, $vencimento, $forn_id]);

            // 5. Log da Nota
            $conn->prepare("INSERT INTO fornecedores_notas_entrada (empresa_id, fornecedor_id, chave_acesso, numero_nota, data_importacao) VALUES (?, ?, ?, ?, NOW())")
                 ->execute([$sessao_empresa_id, $forn_id, $chave, (string)$infNFe->ide->nNF]);

            $conn->commit();
            echo json_encode(['status' => 'success', 'message' => 'Estoque atualizado e contas a pagar geradas com sucesso!']);
            exit();
        }

    } catch (\Throwable $e) {
        if (isset($conn) && $conn->inTransaction()) $conn->rollBack();

        $msgErro = $e->getMessage();
        if (strpos($msgErro, 'LOCAL_VALIDATION:') !== false) {
            $msgLimpa = str_replace('LOCAL_VALIDATION:', '', $msgErro);
            echo json_encode(['status' => 'error_local', 'message' => $msgLimpa]);
        } else {
            echo json_encode([
                'status'  => 'error_gateway',
                'message' => $msgErro,
                'debug'   => [
                    'type' => get_class($e),
                    'file' => basename($e->getFile()),
                    'line' => $e->getLine(),
                ],
            ]);
        }
        exit();
    }

    exit();
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Importar XML | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <style>
        * { box-sizing: border-box; }

        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }

        .import-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; margin-bottom: 30px; }

        .form-panel { background: #fff; padding: 40px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); border-top: 4px solid var(--cpxb-blue); text-align: center; display: flex; flex-direction: column; justify-content: space-between; height: 100%; }
        .form-panel.highlight { border-top-color: var(--cpxb-pink); }
        .panel-title { font-size: 1.2rem; color: #333; font-weight: 900; margin-bottom: 10px; text-transform: uppercase; }
        .panel-desc { color: #666; font-size: 0.9rem; margin-bottom: 25px; min-height: 40px; }

        .upload-container { width: 100%; margin: 0 auto 20px auto; }
        .file-upload-wrapper { position: relative; width: 100%; height: 160px; border: 3px dashed #b0bec5; border-radius: 12px; background-color: #f8f9fa; display: flex; flex-direction: column; align-items: center; justify-content: center; transition: all 0.3s ease; cursor: pointer; }
        .file-upload-wrapper:hover, .file-upload-wrapper.dragover { border-color: var(--cpxb-blue); background-color: #e3f2fd; }
        .file-upload-wrapper input[type="file"] { position: absolute; top: 0; left: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; z-index: 10; }

        .upload-icon { font-size: 3rem; margin-bottom: 10px; opacity: 0.6; }
        .upload-text { font-size: 1rem; color: #546e7a; font-weight: bold; margin: 0; }
        .file-name-display { display: none; margin-top: 10px; font-weight: bold; color: var(--success-color, #2e7d32); background: #e8f5e9; padding: 8px 10px; border-radius: 6px; font-size: 0.85rem; word-break: break-all; border: 1px solid #c8e6c9; }

        .key-input-container { margin-bottom: 20px; text-align: left; }
        .key-input-container label { display: block; font-weight: bold; color: #333; margin-bottom: 8px; font-size: 0.9rem; }
        .form-control { padding: 15px; border: 2px solid #cfd8dc; border-radius: 6px; font-size: 1.1rem; width: 100%; font-family: monospace; text-align: center; letter-spacing: 1px; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-pink); outline: none; box-shadow: 0 0 10px rgba(216, 27, 96, 0.2); }
        .form-control:disabled { background: #f5f5f5; color: #888; border-color: #ddd; cursor: not-allowed; }

        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 15px 20px; border: none; border-radius: 6px; cursor: pointer; font-weight: 900; font-size: 1rem; width: 100%; text-transform: uppercase; transition: 0.3s; box-shadow: 0 4px 15px rgba(21, 101, 192, 0.3); margin-top: auto; }
        .btn-action:hover { background: var(--cpxb-black); transform: translateY(-2px); box-shadow: 0 6px 20px rgba(0, 0, 0, 0.2); }
        .btn-action:disabled { background: #9e9e9e !important; cursor: not-allowed; box-shadow: none; transform: none; }

        .btn-camera { background: #37474f; color: #fff; border: none; padding: 15px 20px; border-radius: 6px; cursor: pointer; font-weight: 900; font-size: 1rem; width: 100%; text-transform: uppercase; transition: 0.3s; margin-bottom: 15px; display: flex; align-items: center; justify-content: center; gap: 10px; }
        .btn-camera:hover { background: var(--cpxb-pink); }

        /* Status de aguardando captcha (Opção 3) */
        .captcha-status-box { display: none; margin-top: 12px; padding: 12px 14px; border-radius: 6px; background: #fff8e1; border: 1px solid #ffe082; color: #e65100; font-size: 0.88rem; font-weight: 600; text-align: center; }
        .captcha-status-box .spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid #e65100; border-top-color: transparent; border-radius: 50%; animation: spin 0.7s linear infinite; margin-right: 6px; vertical-align: middle; }
        @keyframes spin { to { transform: rotate(360deg); } }

        .dep-modal { width: 560px; max-width: 95vw; }
        .dep-title { margin: 0 0 8px 0; color: #263238; font-size: 1.3rem; font-weight: 900; text-transform: uppercase; text-align: left; }
        .dep-subtitle { margin: 0 0 14px 0; color: #546e7a; font-size: 0.95rem; text-align: left; }
        .dep-list { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 10px; }
        .dep-item { border: 1px solid #d7dee3; border-radius: 8px; padding: 10px 12px; background: #fafcfe; text-align: left; }
        .dep-item strong { display: block; color: #263238; margin-bottom: 4px; font-size: 0.92rem; }
        .dep-item p { margin: 0; color: #546e7a; font-size: 0.9rem; }
        .dep-item a { color: var(--cpxb-blue, #1565c0); font-weight: 700; text-decoration: none; }
        .dep-item a:hover { text-decoration: underline; }
        .dep-consent { margin-top: 14px; padding: 12px; border-radius: 8px; background: #fff8e1; border: 1px solid #ffe082; text-align: left; }
        .dep-consent label { display: flex; align-items: flex-start; gap: 8px; color: #37474f; font-size: 0.9rem; font-weight: 600; line-height: 1.35; }
        .dep-actions { display: flex; gap: 10px; margin-top: 16px; }
        .dep-actions .btn-action { margin-top: 0; }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; backdrop-filter: blur(4px); }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 800px; max-width: 95vw; max-height: 90vh; overflow-y: auto; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }

        #camera-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10500; justify-content: center; align-items: center; flex-direction: column; }
        #reader { width: 100%; max-width: 600px; background: #000; border: 2px solid var(--cpxb-pink); border-radius: 8px; overflow: hidden; }
        .btn-close-camera { background: #ff5252; color: #fff; border: none; padding: 15px 30px; border-radius: 30px; font-weight: 900; margin-top: 20px; cursor: pointer; font-size: 1.1rem; text-transform: uppercase; }

        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 20px; text-align: left; }
        .form-group { display: flex; flex-direction: column; }
        .form-group.full { grid-column: 1 / -1; }
        .form-group label { font-size: 0.85rem; color: #555; font-weight: bold; margin-bottom: 5px; }

        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border: 1px solid var(--border-color, #eee); border-radius: 6px; }
        .data-table { width: 100%; min-width: 700px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 8px 6px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; font-size: 0.85rem; }
        .data-table th { background: var(--bg-light, #f4f6f8); color: #333; text-transform: uppercase; font-size: 0.8rem; }

        .produto-existente { background-color: #e8f5e9 !important; }
        .produto-novo { background-color: #ffebee !important; }
        .status-icone { font-size: 1.2rem; margin-right: 5px; }

        .alert-warning-previa { background: #fff3cd; color: #e65100; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #ff9800; display: none; text-align: left; }

        @media (max-width: 900px) {
            .import-grid { grid-template-columns: 1fr; }
            .form-panel { padding: 30px 20px; }
        }
        @media (max-width: 480px) {
            .form-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <!-- Modal de Alerta Global -->
    <div id="modal-alerta" class="modal-overlay" style="z-index: 12000;">
        <div class="modal-content" id="alerta-box" style="width: 400px; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px; padding: 25px;">
            <div id="alerta-icon" style="font-size: 3.5rem; line-height: 1;">ℹ️</div>
            <h3 id="alerta-title" style="font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase;">Atenção</h3>
            <p id="alerta-msg" style="font-size: 1rem; color: #546e7a; margin-bottom: 10px;">Mensagem</p>
            <button class="btn-action" id="btn-alerta-ok" onclick="document.getElementById('modal-alerta').style.display='none'" style="width: 100%;">OK [ENTER]</button>
        </div>
    </div>

    <!-- Modal de pendências da Opção 3 -->
    <div id="modal-dependencias" class="modal-overlay" style="z-index: 11050;">
        <div class="modal-content dep-modal" style="border-top-color: var(--cpxb-blue, #1565c0);">
            <h3 class="dep-title">Validação de Dependências (CPXB Agent)</h3>
            <p class="dep-subtitle">Antes da consulta direta, confirme os itens abaixo.</p>

            <ul id="depPendenciasList" class="dep-list"></ul>

            <div id="depConsentWrap" class="dep-consent" style="display:none;">
                <label>
                    <input type="checkbox" id="depConsentCheck">
                    <span id="depConsentTxt">Autorizo o uso do certificado neste dispositivo.</span>
                </label>
            </div>

            <div class="dep-actions">
                <button type="button" class="btn-action" id="btnDepFechar" style="width: 32%; background: #9e9e9e;">Fechar</button>
                <button type="button" class="btn-action" id="btnDepScriptCert" style="width: 34%; background: var(--cpxb-blue, #1565c0); display:none;">Instalar CPXB Agent</button>
                <button type="button" class="btn-action" id="btnDepContinuar" style="width: 34%; background: var(--success-color, #2e7d32); display:none;">Autorizar e Continuar</button>
            </div>
        </div>
    </div>

    <!-- Modal de Prévia -->
    <div id="modal-previa" class="modal-overlay">
        <div class="modal-content" style="border-top-color: var(--cpxb-blue, #1565c0);">
            <h3 style="color: var(--cpxb-blue, #1565c0); margin-top: 0; margin-bottom: 5px; text-transform: uppercase;">Prévia da Importação</h3>
            <p style="color: #666; font-size: 0.9rem; margin-bottom: 20px; text-align: left;">Confira os dados da nota e selecione os itens a processar.</p>

            <div id="previaAviso" class="alert-warning-previa">
                ⚠️ ATENÇÃO: Esta nota fiscal já consta no banco de dados. Se prosseguir, a operação será bloqueada pelo sistema.
            </div>

            <div class="form-grid">
                <div class="form-group full">
                    <label>Fornecedor (Razão Social)</label>
                    <input type="text" id="prev_forn_nome" class="form-control" disabled>
                </div>
                <div class="form-group">
                    <label>CNPJ do Fornecedor</label>
                    <input type="text" id="prev_forn_cnpj" class="form-control" disabled>
                </div>
                <div class="form-group">
                    <label>Status do Fornecedor</label>
                    <input type="text" id="prev_forn_status" class="form-control" disabled style="font-weight: bold;">
                </div>
                <div class="form-group full">
                    <label>Chave de Acesso</label>
                    <input type="text" id="prev_chave" class="form-control" disabled style="font-size: 0.9rem;">
                </div>
            </div>

            <!-- Campo de margem global -->
            <div style="display: flex; align-items: center; gap: 15px; margin-bottom: 15px;">
                <label style="font-weight: bold; white-space: nowrap;">Margem de Lucro (%):</label>
                <input type="number" id="margemLucroGlobal" class="form-control" value="30" step="0.01" min="0" style="width: 120px; padding: 8px;" oninput="recalcularPrecosPorMargem()">
                <small style="color: #666;">(altera todos os preços de venda)</small>
            </div>

            <div class="table-responsive" style="max-height: 300px; overflow-y: auto; margin-bottom: 15px;">
                <table class="data-table" id="tabelaPrevia">
                    <thead style="position: sticky; top: 0; background: #f4f6f8; z-index: 10;">
                        <tr>
                            <th style="width: 30px;"><input type="checkbox" id="selectAllCheckbox" onchange="toggleAllItens(this)" checked></th>
                            <th>Produto</th>
                            <th style="width: 80px; text-align: center;">NCM</th>
                            <th style="width: 80px; text-align: center;">CFOP</th>
                            <th style="width: 80px; text-align: right;">Qtd</th>
                            <th style="width: 90px; text-align: right;">V. Unit (Custo)</th>
                            <th style="width: 110px; text-align: right;">V. Venda (R$)</th>
                            <th style="width: 90px; text-align: right;">V. Total</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>

            <div style="display:flex; justify-content:space-between; align-items:center; border-top: 2px solid #eee; padding-top: 15px; margin-bottom: 20px;">
                <span style="font-weight:bold; font-size: 1.1rem; color: #333;">Total da Nota:</span>
                <span id="prev_total" style="font-weight:900; font-size: 1.3rem; color: var(--success-color, #2e7d32);">R$ 0,00</span>
            </div>

            <div style="display: flex; gap: 10px;">
                <button class="btn-action" style="width: 40%; background: #9e9e9e;" onclick="fecharPrevia()">CANCELAR</button>
                <button class="btn-action" id="btnFinalizarImportacao" style="width: 60%; background: var(--success-color, #2e7d32);" onclick="finalizarImportacao()">FINALIZAR IMPORTAÇÃO</button>
            </div>
        </div>
    </div>

    <!-- Modal câmera -->
    <div id="camera-modal">
        <div id="reader"></div>
        <button class="btn-close-camera" onclick="pararCamera()">Cancelar / Fechar Câmera</button>
    </div>

    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <div class="page-header">
                <div>
                    <h2>Importação de Estoque (Entrada de NFe)</h2>
                    <p>Alimente seu estoque e o contas a pagar automaticamente usando os dados do Fornecedor.</p>
                </div>
            </div>

            <div class="import-grid">

                <!-- OPÇÃO 1 -->
                <div class="form-panel">
                    <h3 class="panel-title">Opção 1: Enviar Arquivo</h3>
                    <p class="panel-desc">Faça o upload do arquivo físico (.xml) recebido do seu fornecedor.</p>

                    <form id="xmlForm">
                        <div class="upload-container">
                            <div class="file-upload-wrapper" id="dropzone">
                                <input type="file" name="arquivo_xml" id="arquivo_xml" accept=".xml" required>
                                <div class="upload-icon">📄</div>
                                <p class="upload-text">Clique ou arraste o XML aqui</p>
                            </div>
                            <div class="file-name-display" id="fileNameDisplay">Nenhum arquivo selecionado</div>
                        </div>

                        <button type="submit" class="btn-action" id="btnSubmitFile">VER PRÉVIA DO ARQUIVO</button>
                    </form>
                </div>

                <!-- OPÇÃO 2 -->
                <div class="form-panel highlight">
                    <h3 class="panel-title">Opção 2: Efetuar Manifestação de NFe</h3>
                    <p class="panel-desc">Use a câmera para bipar o DANFE ou digite a chave para tentativa de baixa imediata via manifestação.</p>

                    <form id="keyForm">
                        <button type="button" class="btn-camera" onclick="iniciarCamera()">
                            📷 Abrir Câmera do Dispositivo
                        </button>

                        <div class="key-input-container">
                            <label>Ou digite a Chave de Acesso (44 Dígitos):</label>
                            <input type="text" id="chave_acesso" class="form-control" maxlength="80" required placeholder="0000 0000 0000..." autocomplete="off" inputmode="numeric">
                        </div>

                        <button type="submit" class="btn-action" style="background: var(--cpxb-pink);" id="btnSubmitKey">MANIFESTAR E BAIXAR XML</button>
                    </form>
                </div>

                <!-- OPÇÃO 3 -->
                <div class="form-panel">
                    <h3 class="panel-title">Opção 3: Consulta Direta de NFe</h3>
                    <p class="panel-desc">Abre o fluxo de captcha para consulta completa e captura assistida do XML quando a baixa imediata não retorna.</p>

                    <form id="keyFormDireta">
                        <button type="button" class="btn-camera" onclick="iniciarCamera('opcao3')">
                            📷 Abrir Câmera do Dispositivo
                        </button>

                        <div class="key-input-container">
                            <label>Chave de Acesso (44 Dígitos):</label>
                            <input type="text" id="chave_acesso_direta" class="form-control" maxlength="80" required placeholder="0000 0000 0000..." autocomplete="off" inputmode="numeric">
                        </div>

                        <button type="submit" class="btn-action" id="btnSubmitDireta">INICIAR CONSULTA DIRETA</button>

                        <!-- Status inline que substitui o modal de captcha -->
                        <div class="captcha-status-box" id="captchaStatusBox">
                            <span class="spinner"></span>
                            <span id="captchaStatusTxt">Aguardando resolução do captcha...</span>
                        </div>
                    </form>
                </div>

            </div>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let xmlBase64Guardado = '';
        let precosCustoItens = [];
        const OPCAO3_EXTENSAO_DOWNLOAD_URL = <?php echo json_encode((defined('CPXB_EXTENSAO_CHROME_STORE_URL') ? trim((string)CPXB_EXTENSAO_CHROME_STORE_URL) : 'https://chromewebstore.google.com/')); ?>;
        const STORAGE_DEVICE_KEY_OPCAO3 = 'cpxb_opcao3_device_id_v1';
        const STORAGE_CERT_CACHE_OPCAO3 = 'cpxb_opcao3_cert_local_cache_v1';
        const STORAGE_HELPER_BASE_OPCAO3 = 'cpxb_opcao3_helper_base_v1';
        const OPCAO3_HELPER_CANDIDATOS_PADRAO = ['http://127.0.0.1:8000', 'http://localhost:8000'];
        const ORIGIN_PATTERN_SEFAZ = 'https://[*.]nfe.fazenda.gov.br';
        let ultimaDependenciaOpcao3 = null;
        let estadoModalDependenciasOpcao3 = {
            chave: '',
            pendencias: [],
            consentimentoTexto: '',
            permiteScript: false,
        };

        function gerarDeviceIdOpcao3() {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
            return 'dev-' + Date.now() + '-' + Math.random().toString(16).slice(2);
        }

        function obterDeviceIdOpcao3() {
            try {
                let id = localStorage.getItem(STORAGE_DEVICE_KEY_OPCAO3) || '';
                if (!id) {
                    id = gerarDeviceIdOpcao3();
                    localStorage.setItem(STORAGE_DEVICE_KEY_OPCAO3, id);
                }
                return id;
            } catch (_e) {
                return '';
            }
        }

        function obterDeviceNomeOpcao3() {
            const plataforma = String((navigator && navigator.platform) ? navigator.platform : 'desconhecida');
            const idioma = String((navigator && navigator.language) ? navigator.language : 'n/a');
            return `Chrome/${plataforma}/${idioma}`;
        }

        function fecharModalDependenciasOpcao3() {
            const modal = document.getElementById('modal-dependencias');
            if (modal) {
                modal.style.display = 'none';
            }
            const check = document.getElementById('depConsentCheck');
            if (check) {
                check.checked = false;
            }
            const btnContinuar = document.getElementById('btnDepContinuar');
            if (btnContinuar) {
                btnContinuar.dataset.manualInstalled = '0';
                btnContinuar.innerText = 'AUTORIZAR E CONTINUAR';
            }
            const btnScript = document.getElementById('btnDepScriptCert');
            if (btnScript) {
                btnScript.disabled = false;
                btnScript.innerText = 'Instalar CPXB Agent';
            }
            estadoModalDependenciasOpcao3 = { chave: '', pendencias: [], consentimentoTexto: '', permiteScript: false };
        }

        function abrirModalDependenciasOpcao3(pendencias, chave = '') {
            const modal = document.getElementById('modal-dependencias');
            const list = document.getElementById('depPendenciasList');
            const consentWrap = document.getElementById('depConsentWrap');
            const consentTxt = document.getElementById('depConsentTxt');
            const consentCheck = document.getElementById('depConsentCheck');
            const btnContinuar = document.getElementById('btnDepContinuar');
            const btnScript = document.getElementById('btnDepScriptCert');

            if (!modal || !list || !consentWrap || !consentTxt || !consentCheck || !btnContinuar || !btnScript) {
                return;
            }

            const arr = Array.isArray(pendencias) ? pendencias : [];
            estadoModalDependenciasOpcao3 = {
                chave: String(chave || ''),
                pendencias: arr,
                consentimentoTexto: '',
                permiteScript: false,
            };

            list.innerHTML = '';
            let requerConsentimento = false;
            let possuiPendenciaBloqueante = false;
            let textoConsentimento = '';
            let requerScriptInstalacao = false;

            arr.forEach((item) => {
                const codigo = String(item && item.codigo ? item.codigo : '');
                const titulo = String(item && item.titulo ? item.titulo : 'Pendência');
                const descricao = String(item && item.descricao ? item.descricao : '');
                const li = document.createElement('li');
                li.className = 'dep-item';

                if (codigo === 'extensao') {
                    const href = String(item && item.download_url ? item.download_url : OPCAO3_EXTENSAO_DOWNLOAD_URL);
                    li.innerHTML = `<strong>${titulo}</strong><p>${descricao}</p><p style="margin-top:6px;"><a href="${href}" target="_blank" rel="noopener">Baixar extensão no Chrome Web Store</a></p>`;
                    possuiPendenciaBloqueante = true;
                } else if (codigo === 'certificado_device_script') {
                    li.innerHTML = `<strong>${titulo}</strong><p>${descricao}</p>`;
                    requerScriptInstalacao = true;
                    possuiPendenciaBloqueante = true;
                } else if (codigo === 'consentimento_lgpd') {
                    li.innerHTML = `<strong>${titulo}</strong><p>${descricao}</p>`;
                    requerConsentimento = true;
                    textoConsentimento = String(item && item.consentimento_texto ? item.consentimento_texto : 'Autorizo o uso do certificado digital da minha empresa neste dispositivo.');
                } else {
                    li.innerHTML = `<strong>${titulo}</strong><p>${descricao}</p>`;
                    possuiPendenciaBloqueante = true;
                }

                list.appendChild(li);
            });

            if (requerConsentimento) {
                consentWrap.style.display = 'block';
                consentTxt.textContent = textoConsentimento;
                estadoModalDependenciasOpcao3.consentimentoTexto = textoConsentimento;
                consentCheck.checked = false;
            } else {
                consentWrap.style.display = 'none';
                consentCheck.checked = false;
            }

            const somenteConsentimento = requerConsentimento && !possuiPendenciaBloqueante;
            btnContinuar.style.display = somenteConsentimento ? 'inline-block' : 'none';
            btnContinuar.disabled = !somenteConsentimento;
            btnContinuar.innerText = 'AUTORIZAR E CONTINUAR';
            btnContinuar.dataset.manualInstalled = '0';
            btnScript.style.display = requerScriptInstalacao ? 'inline-block' : 'none';
            btnScript.disabled = false;
            btnScript.innerText = 'Instalar CPXB Agent';
            estadoModalDependenciasOpcao3.permiteScript = requerScriptInstalacao;

            modal.style.display = 'flex';
        }

        function getCertCacheOpcao3() {
            try {
                const raw = localStorage.getItem(STORAGE_CERT_CACHE_OPCAO3) || '';
                if (!raw) return {};
                const obj = JSON.parse(raw);
                return (obj && typeof obj === 'object') ? obj : {};
            } catch (_e) {
                return {};
            }
        }

        function setCertCacheOpcao3(cache) {
            try {
                localStorage.setItem(STORAGE_CERT_CACHE_OPCAO3, JSON.stringify(cache || {}));
            } catch (_e) {
            }
        }

        function obterEmpresaIdDependencias(depData) {
            const id = Number(depData && depData.dependencias && depData.dependencias.empresa_id ? depData.dependencias.empresa_id : 0);
            return Number.isFinite(id) && id > 0 ? String(id) : '0';
        }

        function obterCertFingerprintDependencias(depData) {
            const fp = String(
                depData && depData.dependencias && depData.dependencias.certificado && depData.dependencias.certificado.fingerprint_sha1
                    ? depData.dependencias.certificado.fingerprint_sha1
                    : ''
            ).trim().toLowerCase();
            return fp;
        }

        function chaveCacheCertOpcao3(depData, fingerprint) {
            const empresa = obterEmpresaIdDependencias(depData);
            const fp = String(fingerprint || obterCertFingerprintDependencias(depData) || '').trim().toLowerCase();
            return `${empresa}:${fp}`;
        }

        async function fetchJsonComTimeout(url, options = {}, timeoutMs = 10000) {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), timeoutMs);
            try {
                const response = await fetch(url, { ...options, signal: controller.signal });
                const data = await response.json().catch(() => ({}));
                return { response, data };
            } finally {
                clearTimeout(timer);
            }
        }

        function helperProxyViaExtensao(op, payload = {}, extra = {}) {
            return new Promise((resolve, reject) => {
                const reqId = `helper_${Date.now()}_${Math.random().toString(16).slice(2)}`;
                let done = false;
                const timeoutMs = Number(extra && extra.timeout_ms ? extra.timeout_ms : 25000);

                const finalizar = (ok, dataOrErr) => {
                    if (done) return;
                    done = true;
                    window.removeEventListener('message', onMsg);
                    clearTimeout(timer);
                    if (ok) {
                        resolve(dataOrErr || {});
                    } else {
                        reject(dataOrErr instanceof Error ? dataOrErr : new Error(String(dataOrErr || 'Falha no proxy da extensao para helper local.')));
                    }
                };

                const onMsg = (event) => {
                    const d = event && event.data ? event.data : null;
                    if (!d || d.type !== 'ZANTECH_HELPER_PROXY_RESULT') return;
                    if (String(d.request_id || '') !== reqId) return;
                    if (d.ok) {
                        finalizar(true, d.data || {});
                    } else {
                        finalizar(false, new Error(String(d.error || 'Falha no helper proxy local.')));
                    }
                };

                const timer = setTimeout(() => {
                    finalizar(false, new Error('Tempo excedido aguardando retorno da extensao para helper local.'));
                }, timeoutMs);

                window.addEventListener('message', onMsg);
                window.postMessage({
                    action: 'ZANTECH_HELPER_PROXY',
                    request_id: reqId,
                    op: String(op || ''),
                    payload: payload && typeof payload === 'object' ? payload : {},
                    base: String(extra && extra.base ? extra.base : ''),
                    candidates: Array.isArray(extra && extra.candidates) ? extra.candidates : [],
                }, '*');
            });
        }

        function baixarEAbrirInstaladorViaExtensao(scriptBase64, filename, timeoutMs = 12000) {
            return new Promise((resolve, reject) => {
                const reqId = `inst_${Date.now()}_${Math.random().toString(16).slice(2)}`;
                let done = false;

                const finalizar = (ok, dataOrErr) => {
                    if (done) return;
                    done = true;
                    window.removeEventListener('message', onMsg);
                    clearTimeout(timer);
                    if (ok) {
                        resolve(dataOrErr || {});
                    } else {
                        reject(dataOrErr instanceof Error ? dataOrErr : new Error(String(dataOrErr || 'Falha ao baixar/abrir instalador via extensao.')));
                    }
                };

                const onMsg = (event) => {
                    const d = event && event.data ? event.data : null;
                    if (!d || d.type !== 'ZANTECH_DOWNLOAD_AND_OPEN_INSTALLER_RESULT') return;
                    if (String(d.request_id || '') !== reqId) return;
                    if (d.ok) {
                        finalizar(true, d.data || {});
                    } else {
                        finalizar(false, new Error(String(d.error || 'Falha ao baixar/abrir instalador via extensao.')));
                    }
                };

                const timer = setTimeout(() => {
                    finalizar(false, new Error('Tempo excedido aguardando download/abertura do instalador pela extensao.'));
                }, Math.max(4000, Number(timeoutMs) || 12000));

                window.addEventListener('message', onMsg);
                try {
                    window.postMessage({
                        action: 'ZANTECH_DOWNLOAD_AND_OPEN_INSTALLER',
                        request_id: reqId,
                        script_base64: String(scriptBase64 || ''),
                        filename: String(filename || 'CPXB_Instalar_Agent.ps1'),
                    }, '*');
                } catch (_e) {
                    finalizar(false, new Error('Nao foi possivel solicitar download/abertura do instalador pela extensao.'));
                }
            });
        }

        function obterInfoExtensaoOpcao3(timeoutMs = 6000) {
            return new Promise((resolve, reject) => {
                const reqId = `extinfo_${Date.now()}_${Math.random().toString(16).slice(2)}`;
                let done = false;

                const finalizar = (ok, dataOrErr) => {
                    if (done) return;
                    done = true;
                    window.removeEventListener('message', onMsg);
                    clearTimeout(timer);
                    if (ok) {
                        resolve(dataOrErr || {});
                    } else {
                        reject(dataOrErr instanceof Error ? dataOrErr : new Error(String(dataOrErr || 'Falha ao obter identificacao da extensao CPXB.')));
                    }
                };

                const onMsg = (event) => {
                    const d = event && event.data ? event.data : null;
                    if (!d || d.type !== 'ZANTECH_EXTENSION_INFO_RESULT') return;
                    if (String(d.request_id || '') !== reqId) return;
                    if (d.ok && d.data && d.data.id) {
                        finalizar(true, d.data);
                    } else {
                        finalizar(false, new Error(String(d.error || 'Nao foi possivel identificar a extensao CPXB instalada.')));
                    }
                };

                const timer = setTimeout(() => {
                    finalizar(false, new Error('Tempo excedido aguardando identificacao da extensao CPXB.'));
                }, Math.max(2000, Number(timeoutMs) || 6000));

                window.addEventListener('message', onMsg);
                try {
                    window.postMessage({
                        action: 'ZANTECH_GET_EXTENSION_INFO',
                        request_id: reqId
                    }, '*');
                } catch (_e) {
                    finalizar(false, new Error('Nao foi possivel solicitar identificacao da extensao CPXB.'));
                }
            });
        }

        async function obterPayloadCertificadoDispositivoOpcao3(chave) {
            const chaveLimpa = String(chave || '').replace(/\D/g, '');
            if (chaveLimpa.length !== 44) {
                throw new Error('Chave de acesso invalida para preparar o certificado local.');
            }

            const body = {
                acao: 'opcao3_payload_certificado_dispositivo',
                origem_fluxo: 'opcao3',
                chave_acesso: chaveLimpa,
                device_id: obterDeviceIdOpcao3(),
                device_name: obterDeviceNomeOpcao3(),
            };

            const { response, data } = await fetchJsonComTimeout('importar_xml.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            }, 30000);

            if (!response.ok || !data || data.status !== 'success' || !data.certificado_device) {
                const detalhe = data && data.message ? String(data.message) : 'Nao foi possivel preparar o certificado da empresa para instalacao local.';
                throw new Error(detalhe);
            }

            return data.certificado_device;
        }

        async function baixarScriptInstalacaoCertificadoOpcao3(chave) {
            const chaveLimpa = String(chave || '').replace(/\D/g, '');
            if (chaveLimpa.length !== 44) {
                throw new Error('Chave de acesso invalida para gerar o instalador do CPXB Agent.');
            }

            const extInfo = await obterInfoExtensaoOpcao3(7000);
            const extensionId = String(extInfo && extInfo.id ? extInfo.id : '').trim();
            if (!extensionId) {
                throw new Error('Nao foi possivel identificar a extensao CPXB ativa para gerar o instalador do CPXB Agent.');
            }

            const body = {
                acao: 'opcao3_script_instalacao_windows',
                origem_fluxo: 'opcao3',
                chave_acesso: chaveLimpa,
                device_id: obterDeviceIdOpcao3(),
                device_name: obterDeviceNomeOpcao3(),
                extension_id: extensionId,
            };

            const { response, data } = await fetchJsonComTimeout('importar_xml.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            }, 40000);

            if (!response.ok || !data || data.status !== 'success' || !data.script_base64) {
                const detalhe = data && data.message
                    ? String(data.message)
                    : 'Nao foi possivel gerar o instalador do CPXB Agent.';
                throw new Error(detalhe);
            }

            const base64 = String(data.script_base64 || '');
            let scriptText = '';
            try {
                scriptText = atob(base64);
            } catch (_e) {
                throw new Error('Falha ao decodificar o instalador retornado pelo servidor.');
            }

            const filename = String(data.script_filename || 'CPXB_Instalar_Agent.ps1').trim() || 'CPXB_Instalar_Agent.ps1';

            try {
                const extOut = await baixarEAbrirInstaladorViaExtensao(base64, filename, 12000);
                return {
                    ...data,
                    install_opened: !!(extOut && extOut.opened),
                    install_open_error: extOut && extOut.openError ? String(extOut.openError) : '',
                    install_download_id: extOut && extOut.downloadId ? extOut.downloadId : null,
                };
            } catch (_extInstallErr) {
                // fallback: download manual quando o auto-open falhar
            }

            const blob = new Blob(["\uFEFF", scriptText], { type: 'text/plain;charset=utf-8' });
            const href = URL.createObjectURL(blob);
            try {
                const a = document.createElement('a');
                a.href = href;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                a.remove();
            } finally {
                setTimeout(() => URL.revokeObjectURL(href), 4000);
            }

            return {
                ...data,
                install_opened: false,
                install_open_error: 'A extensao nao conseguiu abrir automaticamente. Execute o arquivo baixado manualmente.',
            };
        }

        function montarCandidatosHelperLocal(payloadCert) {
            const candidatos = [];
            const push = (v) => {
                const base = String(v || '').trim().replace(/\/+$/, '');
                if (!base) return;
                if (!candidatos.includes(base)) candidatos.push(base);
            };

            try {
                push(localStorage.getItem(STORAGE_HELPER_BASE_OPCAO3) || '');
            } catch (_e) {
            }
            push(window.CPXB_CERT_HELPER_BASE || '');

            const fromPayload = Array.isArray(payloadCert && payloadCert.helper_candidates) ? payloadCert.helper_candidates : [];
            fromPayload.forEach(push);
            OPCAO3_HELPER_CANDIDATOS_PADRAO.forEach(push);
            return candidatos;
        }

        async function descobrirHelperLocalBase(payloadCert) {
            const candidatos = montarCandidatosHelperLocal(payloadCert);
            let ultimoErro = '';

            try {
                const viaExtensao = await helperProxyViaExtensao('descobrir', {}, {
                    candidates: candidatos,
                    timeout_ms: 12000,
                });
                const baseOk = String(viaExtensao && viaExtensao.base ? viaExtensao.base : '').trim().replace(/\/+$/, '');
                if (baseOk) {
                    try {
                        localStorage.setItem(STORAGE_HELPER_BASE_OPCAO3, baseOk);
                    } catch (_e) {
                    }
                    return baseOk;
                }
            } catch (_proxyErr) {
            }

            for (const base of candidatos) {
                try {
                    const { response, data } = await fetchJsonComTimeout(`${base}/api/certificado/status`, {
                        method: 'GET',
                    }, 4000);

                    if (response.ok && data && data.status === 'success') {
                        try {
                            localStorage.setItem(STORAGE_HELPER_BASE_OPCAO3, base);
                        } catch (_e) {
                        }
                        return base;
                    }

                    ultimoErro = `helper ${base} indisponivel`;
                } catch (err) {
                    ultimoErro = err && err.message ? String(err.message) : `helper ${base} indisponivel`;
                }
            }

            throw new Error(`Nao foi possivel localizar o runtime local CPXB (Native Host/API local) (${candidatos.join(' , ')}). ${ultimoErro}`);
        }

        async function solicitarPermissaoPolicyLocal(baseHelper, originPattern) {
            const tentar = async (scope) => {
                try {
                    const outProxy = await helperProxyViaExtensao('policy', {
                        origin_pattern: String(originPattern || ORIGIN_PATTERN_SEFAZ),
                        scope: scope,
                    }, {
                        base: baseHelper,
                        timeout_ms: 30000,
                    });
                    if (outProxy && outProxy.policy) {
                        return outProxy;
                    }
                } catch (_proxyPolicyErr) {
                }

                const { response, data } = await fetchJsonComTimeout(`${baseHelper}/api/certificado/solicitar-permissao-policy`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        origin_pattern: String(originPattern || ORIGIN_PATTERN_SEFAZ),
                        scope: scope,
                    }),
                }, 15000);

                if (!response.ok || !data || data.status !== 'success') {
                    const msg = data && data.detail ? String(data.detail) : `Falha ao solicitar permissao policy (${scope}).`;
                    throw new Error(msg);
                }
                return data;
            };

            try {
                await tentar('HKCU');
                return;
            } catch (_hkcuErr) {
                await tentar('HKLM');
            }
        }

        async function ativarCertificadoLocalNoHelper(baseHelper, payloadCert) {
            const originPattern = String(payloadCert && payloadCert.origin_pattern ? payloadCert.origin_pattern : ORIGIN_PATTERN_SEFAZ);
            const certBase64 = String(payloadCert && payloadCert.cert_base64 ? payloadCert.cert_base64 : '');
            const certPassword = String(payloadCert && payloadCert.cert_password ? payloadCert.cert_password : '');
            const certFilename = String(payloadCert && payloadCert.arquivo_nome ? payloadCert.arquivo_nome : 'tenant-cert.pfx');

            if (!certBase64 || !certPassword) {
                throw new Error('Payload do certificado local incompleto.');
            }

            const executarAtivar = async () => {
                try {
                    const outProxy = await helperProxyViaExtensao('ativar', {
                        origin_pattern: originPattern,
                        cert_base64: certBase64,
                        cert_password: certPassword,
                        cert_filename: certFilename,
                    }, {
                        base: baseHelper,
                        timeout_ms: 70000,
                    });
                    if (outProxy && outProxy.ativacao) {
                        return outProxy.ativacao;
                    }
                } catch (_proxyAtivarErr) {
                }

                const { response, data } = await fetchJsonComTimeout(`${baseHelper}/api/certificado/ativar`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        origin_pattern: originPattern,
                        cert_base64: certBase64,
                        cert_password: certPassword,
                        cert_filename: certFilename,
                    }),
                }, 45000);

                if (!response.ok || !data || data.status !== 'success') {
                    const detalhe = data && data.detail ? String(data.detail) : 'Falha ao ativar certificado local no helper.';
                    throw new Error(detalhe);
                }
                return data;
            };

            let ativacao = await executarAtivar();
            let cert = (ativacao && ativacao.certificado) ? ativacao.certificado : {};
            let autoSelect = !!(cert && cert.auto_select_configurado);
            let modoManual = !!(cert && cert.modo_manual);

            if (!autoSelect || modoManual) {
                await solicitarPermissaoPolicyLocal(baseHelper, originPattern);
                ativacao = await executarAtivar();
                cert = (ativacao && ativacao.certificado) ? ativacao.certificado : {};
                autoSelect = !!(cert && cert.auto_select_configurado);
                modoManual = !!(cert && cert.modo_manual);
            }

            if (!autoSelect || modoManual) {
                throw new Error('Nao foi possivel ativar auto-selecao do certificado local neste dispositivo.');
            }

            return ativacao;
        }

        async function garantirCertificadoNoDispositivoOpcao3(chave, depData) {
            const fingerprint = obterCertFingerprintDependencias(depData);
            if (!fingerprint) {
                throw new Error('Nao foi possivel identificar o fingerprint do certificado da empresa.');
            }

            const cacheKey = chaveCacheCertOpcao3(depData, fingerprint);
            const cache = getCertCacheOpcao3();
            if (cacheKey && cache[cacheKey] && cache[cacheKey].ok === 1) {
                const cacheItem = cache[cacheKey];
                if (cacheItem.manual_ok === 1) {
                    // Legacy: estado "manual_ok" nao garante que certificado/policy foram ativados.
                    // Sempre remove para forcar ativacao real via Agent.
                    delete cache[cacheKey];
                    setCertCacheOpcao3(cache);
                }
                const helperBaseCache = String(cacheItem.helper_base || '').trim().replace(/\/+$/, '');
                if (helperBaseCache) {
                    try {
                        const statusProxy = await helperProxyViaExtensao('status', {}, {
                            base: helperBaseCache,
                            timeout_ms: 6000,
                        });
                        const certProxy = statusProxy && statusProxy.status && statusProxy.status.certificado
                            ? statusProxy.status.certificado
                            : {};
                        const thumbOkProxy = !cacheItem.thumbprint
                            || String(certProxy.thumbprint || '').toUpperCase() === String(cacheItem.thumbprint).toUpperCase();
                        if (!!certProxy.auto_select_configurado && thumbOkProxy) {
                            return cacheItem;
                        }
                    } catch (_proxyStatusErr) {
                    }
                    try {
                        const { response, data } = await fetchJsonComTimeout(`${helperBaseCache}/api/certificado/status`, {
                            method: 'GET',
                        }, 3500);
                        const cert = data && data.certificado ? data.certificado : {};
                        const thumbOk = !cacheItem.thumbprint
                            || String(cert.thumbprint || '').toUpperCase() === String(cacheItem.thumbprint).toUpperCase();
                        if (response.ok && data && data.status === 'success' && !!cert.auto_select_configurado && thumbOk) {
                            return cacheItem;
                        }
                    } catch (_e) {
                        // Se o helper estiver fora ou inconsistente, tenta reativar abaixo.
                    }
                }
            }

            setCaptchaStatus(true, 'Aplicando certificado da empresa neste dispositivo...');

            let payloadCert = null;
            let baseHelper = '';
            let ativacao = null;
            try {
                payloadCert = await obterPayloadCertificadoDispositivoOpcao3(chave);
                baseHelper = await descobrirHelperLocalBase(payloadCert);
                ativacao = await ativarCertificadoLocalNoHelper(baseHelper, payloadCert);
            } catch (_helperNaoDisponivelErr) {
                setCaptchaStatus(false);
                abrirModalDependenciasOpcao3([
                    {
                        codigo: 'certificado_device_script',
                        titulo: 'Instalação do CPXB Agent pendente',
                        descricao: 'Nao foi possivel detectar o CPXB Agent neste dispositivo. Baixe o instalador oficial, execute 1 vez no Windows e depois clique em "Ja Instalei, Continuar".',
                    }
                ], chave);
                throw new Error('CPXB_PENDING_DEP_MODAL');
            }

            const novoCache = getCertCacheOpcao3();
            if (cacheKey) {
                novoCache[cacheKey] = {
                    ok: 1,
                    helper_base: baseHelper,
                    ativado_em: Date.now(),
                    manual_ok: 0,
                    thumbprint: ativacao && ativacao.certificado && ativacao.certificado.thumbprint
                        ? String(ativacao.certificado.thumbprint)
                        : '',
                };
                setCertCacheOpcao3(novoCache);
            }

            return novoCache[cacheKey] || { ok: 1, helper_base: baseHelper };
        }

        // ==========================================
        // UI & HELPERS
        // ==========================================
        function mostrarModalAlerta(titulo, mensagem, tipo = 'info') {
            const iconEl = document.getElementById('alerta-icon');
            const boxEl  = document.getElementById('alerta-box');
            const btnEl  = document.getElementById('btn-alerta-ok');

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
                boxEl.style.borderTop = '6px solid #ff9800';
                btnEl.style.background = '#ff9800';
            }

            document.getElementById('alerta-title').innerText = titulo;
            document.getElementById('alerta-msg').innerText   = mensagem;
            document.getElementById('modal-alerta').style.display = 'flex';
            setTimeout(() => btnEl.focus(), 50);
        }

        document.addEventListener('keydown', function(e) {
            if (document.getElementById('modal-alerta').style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    document.getElementById('modal-alerta').style.display = 'none';
                    if (btnSubmitDireta.innerText === 'AGUARDANDO CAPTCHA...' || fluxoCaptchaPendente) {
                        limparFluxoOpcao3();
                        resetarBotaoDireta();
                    }
                }
            }
        });
        document.getElementById('btn-alerta-ok').addEventListener('click', function() {
            document.getElementById('modal-alerta').style.display = 'none';
            if (btnSubmitDireta.innerText === 'AGUARDANDO CAPTCHA...' || fluxoCaptchaPendente) {
                limparFluxoOpcao3();
                resetarBotaoDireta();
            }
        });
        document.getElementById('btnDepFechar').addEventListener('click', function() {
            fecharModalDependenciasOpcao3();
            resetarBotaoDireta();
        });
        document.getElementById('depConsentCheck').addEventListener('change', function(e) {
            const btnContinuar = document.getElementById('btnDepContinuar');
            if (btnContinuar.style.display !== 'none') {
                btnContinuar.disabled = !e.target.checked;
            }
        });
        document.getElementById('btnDepScriptCert').addEventListener('click', async function() {
            const chave = String(estadoModalDependenciasOpcao3.chave || '').replace(/\D/g, '');
            if (chave.length !== 44) {
                mostrarModalAlerta('Atenção', 'Chave de acesso inválida para gerar o instalador do CPXB Agent.', 'warning');
                return;
            }

            const btnScript = document.getElementById('btnDepScriptCert');
            const btnContinuar = document.getElementById('btnDepContinuar');
            btnScript.disabled = true;
            const textoOriginal = btnScript.innerText;
            btnScript.innerText = 'GERANDO INSTALADOR...';
            try {
                const outInstall = await baixarScriptInstalacaoCertificadoOpcao3(chave);
                btnContinuar.style.display = 'inline-block';
                btnContinuar.disabled = false;
                btnContinuar.innerText = 'JÁ INSTALEI, CONTINUAR';
                btnContinuar.dataset.manualInstalled = '1';
                if (outInstall && outInstall.install_opened) {
                    mostrarModalAlerta(
                        'Instalador Aberto',
                        'O instalador do CPXB Agent foi aberto automaticamente. Autorize a elevacao (UAC), conclua e depois clique em "Ja Instalei, Continuar".',
                        'warning'
                    );
                } else {
                    const detalheExtra = (outInstall && outInstall.install_open_error) ? ` Detalhe: ${String(outInstall.install_open_error)}` : '';
                    mostrarModalAlerta(
                        'Instalador Gerado',
                        'Arquivos do instalador baixados. Execute o arquivo .cmd no Windows, aceite a elevacao (UAC) e depois clique em "Ja Instalei, Continuar".' + detalheExtra,
                        'warning'
                    );
                }
            } catch (_err) {
                const detalhe = (_err && _err.message) ? String(_err.message) : 'Falha ao gerar o instalador do CPXB Agent.';
                try { console.error('Falha ao gerar script opcao3:', _err); } catch (_e) {}
                mostrarModalAlerta('Erro de Integração', detalhe, 'error');
            } finally {
                btnScript.disabled = false;
                btnScript.innerText = textoOriginal;
            }
        });
        document.getElementById('btnDepContinuar').addEventListener('click', async function() {
            const chave = String(estadoModalDependenciasOpcao3.chave || '').replace(/\D/g, '');
            const consent = document.getElementById('depConsentCheck').checked;
            const consentWrap = document.getElementById('depConsentWrap');
            const consentVisible = !!(consentWrap && consentWrap.style.display !== 'none');
            if (chave.length !== 44) {
                mostrarModalAlerta('Atenção', 'Chave de acesso inválida para continuar a consulta.', 'warning');
                return;
            }
            if (consentVisible && !consent) {
                mostrarModalAlerta('Atenção', 'Marque a autorização LGPD para continuar.', 'warning');
                return;
            }

            const btnContinuar = document.getElementById('btnDepContinuar');
            btnContinuar.disabled = true;
            btnContinuar.innerText = 'AUTORIZANDO...';
            btnSubmitDireta.disabled = true;
            btnSubmitDireta.innerText = 'VALIDANDO AMBIENTE...';

            try {
                const dep = await validarDependenciasOpcao3(chave, consentVisible ? consent : false);
                if (!dep.ok) {
                    btnContinuar.disabled = false;
                    btnContinuar.innerText = 'AUTORIZAR E CONTINUAR';
                    resetarBotaoDireta();
                    return;
                }

                await garantirCertificadoNoDispositivoOpcao3(chave, dep.data);
                fecharModalDependenciasOpcao3();
                btnContinuar.innerText = 'AUTORIZAR E CONTINUAR';
                btnContinuar.dataset.manualInstalled = '0';
                await executarInicioConsultaDireta(chave);
            } catch (_err) {
                btnContinuar.disabled = false;
                btnContinuar.innerText = 'AUTORIZAR E CONTINUAR';
                btnContinuar.dataset.manualInstalled = '0';
                resetarBotaoDireta();
                const detalhe = (_err && _err.message) ? String(_err.message) : 'Falha ao validar dependências da consulta direta.';
                if (detalhe === 'CPXB_PENDING_DEP_MODAL') {
                    return;
                }
                mostrarModalAlerta('Erro de Integração', detalhe, 'error');
            }
        });

        // Helper: exibe / oculta status de captcha na Opção 3
        function setCaptchaStatus(visivel, texto = '') {
            const box = document.getElementById('captchaStatusBox');
            const txt = document.getElementById('captchaStatusTxt');
            box.style.display = visivel ? 'block' : 'none';
            if (texto) txt.textContent = texto;
        }

        function limparFluxoOpcao3() {
            fluxoCaptchaPendente = null;
            fluxoHtmlDiretoAtivo = false;
            tentandoReconsultaAposCaptcha = false;
            inputChaveDireta.value = '';
            setCaptchaStatus(false);
            fecharPopupFallback();
            if (watchdogOpcao3Timer) {
                clearTimeout(watchdogOpcao3Timer);
                watchdogOpcao3Timer = null;
            }
        }

        function resetarBotaoDireta() {
            btnSubmitDireta.disabled  = false;
            btnSubmitDireta.innerText = 'INICIAR CONSULTA DIRETA';
            setCaptchaStatus(false);
            fecharPopupFallback();
            if (watchdogOpcao3Timer) {
                clearTimeout(watchdogOpcao3Timer);
                watchdogOpcao3Timer = null;
            }
        }

        function fecharPopupFallback() {
            try {
                if (popupFallbackRef && !popupFallbackRef.closed) {
                    popupFallbackRef.close();
                }
            } catch (_e) {}
            popupFallbackRef = null;
        }

        function aguardarStatusPopupExtensao(maxMs = 2200, stepMs = 120) {
            return new Promise((resolve) => {
                const inicio = Date.now();
                const tick = () => {
                    if (ultimoStatusPopupExtensao && (typeof ultimoStatusPopupExtensao.ok === 'boolean')) {
                        resolve(ultimoStatusPopupExtensao);
                        return;
                    }
                    if ((Date.now() - inicio) >= Math.max(400, maxMs)) {
                        resolve(null);
                        return;
                    }
                    setTimeout(tick, Math.max(80, stepMs));
                };
                tick();
            });
        }

        function verificarBridgeExtensaoAtiva(timeoutMs = 1500) {
            if (bridgeExtensaoAtivo) {
                return Promise.resolve(true);
            }

            return new Promise((resolve) => {
                let encerrado = false;
                const finalizar = (ok) => {
                    if (encerrado) return;
                    encerrado = true;
                    window.removeEventListener('message', onReady);
                    resolve(!!ok);
                };

                const onReady = (event) => {
                    if (!event.data || event.data.type !== 'ZANTECH_BRIDGE_READY') return;
                    bridgeExtensaoAtivo = true;
                    finalizar(true);
                };

                window.addEventListener('message', onReady);
                try {
                    window.postMessage({ action: 'ZANTECH_BRIDGE_PING' }, '*');
                } catch (_e) {
                }

                setTimeout(() => finalizar(bridgeExtensaoAtivo), Math.max(600, Number(timeoutMs) || 1500));
            });
        }

        function iniciarWatchdogOpcao3(ms, mensagemErro) {
            if (watchdogOpcao3Timer) {
                clearTimeout(watchdogOpcao3Timer);
            }
            watchdogOpcao3Timer = setTimeout(() => {
                if (fluxoOpcao3Sucesso) return;
                limparFluxoOpcao3();
                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Integração SEFAZ', mensagemErro || 'Tempo excedido aguardando retorno da consulta.', 'error');
            }, Math.max(5000, Number(ms) || 60000));
        }

        // ==========================================
        // FLUXO DO ARQUIVO XML (OPÇÃO 1)
        // ==========================================
        const fileInput     = document.getElementById('arquivo_xml');
        const dropzone      = document.getElementById('dropzone');
        const fileNameDisplay = document.getElementById('fileNameDisplay');
        const formFile      = document.getElementById('xmlForm');
        const btnSubmitFile = document.getElementById('btnSubmitFile');

        fileInput.addEventListener('change', function() {
            if (this.files && this.files.length > 0) {
                const file = this.files[0];
                if (file.name.toLowerCase().endsWith('.xml')) {
                    fileNameDisplay.textContent = 'Selecionado: ' + file.name;
                    fileNameDisplay.style.display = 'block';
                    dropzone.style.borderColor = 'var(--success-color, #2e7d32)';
                    dropzone.style.backgroundColor = '#e8f5e9';
                } else {
                    mostrarModalAlerta('Atenção', 'Por favor, selecione apenas arquivos com a extensão .xml', 'warning');
                    this.value = '';
                    fileNameDisplay.style.display = 'none';
                    dropzone.style.borderColor = '#b0bec5';
                    dropzone.style.backgroundColor = '#f8f9fa';
                }
            }
        });

        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(ev => {
            dropzone.addEventListener(ev, e => { e.preventDefault(); e.stopPropagation(); }, false);
        });
        ['dragenter', 'dragover'].forEach(ev => dropzone.addEventListener(ev, () => dropzone.classList.add('dragover'), false));
        ['dragleave', 'drop'].forEach(ev => dropzone.addEventListener(ev, () => dropzone.classList.remove('dragover'), false));

        formFile.addEventListener('submit', async function(e) {
            e.preventDefault();
            if (!fileInput.files.length) {
                mostrarModalAlerta('Atenção', 'Anexe o arquivo XML antes de processar.', 'warning');
                return;
            }
            btnSubmitFile.disabled  = true;
            btnSubmitFile.innerText = 'GERANDO PRÉVIA...';

            const formData = new FormData();
            formData.append('acao', 'previa_upload');
            formData.append('arquivo_xml', fileInput.files[0]);

            try {
                const res  = await fetch('importar_xml.php', { method: 'POST', body: formData });
                const json = await res.json();
                if (json.status === 'success') {
                    xmlBase64Guardado = json.xml_base64;
                    abrirPrevia(json.dados);
                } else {
                    mostrarModalAlerta('Erro na Leitura', json.message, 'error');
                }
            } catch (err) {
                mostrarModalAlerta('Erro de Rede', 'Falha ao processar o arquivo.', 'error');
            } finally {
                btnSubmitFile.disabled  = false;
                btnSubmitFile.innerText = 'VER PRÉVIA DO ARQUIVO';
            }
        });

        // ==========================================
        // CÂMERA (OPÇÕES 2 e 3)
        // ==========================================
        let html5QrCode  = null;
        let cameraTarget = 'opcao2';

        const formKey         = document.getElementById('keyForm');
        const btnSubmitKey    = document.getElementById('btnSubmitKey');
        const inputChave      = document.getElementById('chave_acesso');
        const formKeyDireta   = document.getElementById('keyFormDireta');
        const btnSubmitDireta = document.getElementById('btnSubmitDireta');
        const inputChaveDireta = document.getElementById('chave_acesso_direta');

        function normalizarChaveAcesso(valor) {
            return String(valor || '').replace(/\D/g, '').slice(0, 44);
        }

        function aplicarMascaraCamposChave() {
            const campos = [inputChave, inputChaveDireta].filter(Boolean);
            campos.forEach((campo) => {
                const sanitizar = () => {
                    campo.value = normalizarChaveAcesso(campo.value);
                };

                campo.addEventListener('input', sanitizar);
                campo.addEventListener('blur', sanitizar);
                campo.addEventListener('change', sanitizar);
                campo.addEventListener('paste', () => {
                    setTimeout(sanitizar, 0);
                });
            });
        }

        aplicarMascaraCamposChave();

        function iniciarCamera(target = 'opcao2') {
            cameraTarget = target;
            document.getElementById('camera-modal').style.display = 'flex';
            if (!html5QrCode) html5QrCode = new Html5Qrcode('reader');

            html5QrCode.start(
                { facingMode: 'environment' },
                { fps: 15, qrbox: { width: 350, height: 100 } },
                (decodedText) => {
                    const chaveLimpa = decodedText.replace(/\D/g, '');
                    if (chaveLimpa.length === 44) {
                        pararCamera();
                        if (cameraTarget === 'opcao3') {
                            inputChaveDireta.value = chaveLimpa;
                        } else {
                            inputChave.value = chaveLimpa;
                        }
                    }
                },
                () => {}
            ).catch(() => {
                mostrarModalAlerta('Erro', 'Erro ao acessar a câmera. Verifique as permissões.', 'error');
                pararCamera();
            });
        }

        function pararCamera() {
            if (html5QrCode && html5QrCode.isScanning) {
                html5QrCode.stop()
                    .then(() => document.getElementById('camera-modal').style.display = 'none')
                    .catch(() => document.getElementById('camera-modal').style.display = 'none');
            } else {
                document.getElementById('camera-modal').style.display = 'none';
            }
        }

        // ==========================================
        // FLUXO CHAVE / MANIFESTAÇÃO (OPÇÃO 2)
        // ==========================================
        async function buscarPreviaPorChave(chave) {
            const res = await fetch('importar_xml.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ acao: 'previa_chave', chave_acesso: chave })
            });
            return res.json();
        }

        formKey.addEventListener('submit', async function(e) {
            e.preventDefault();
            if (inputChave.value.length !== 44) {
                mostrarModalAlerta('Atenção', 'A Chave de Acesso deve conter exatos 44 números.', 'warning');
                return;
            }
            btnSubmitKey.disabled  = true;
            btnSubmitKey.innerText = 'MANIFESTANDO NA SEFAZ...';

            try {
                const json = await buscarPreviaPorChave(inputChave.value);
                if (json.status === 'success') {
                    xmlBase64Guardado = json.xml_base64;
                    abrirPrevia(json.dados);
                } else if (json.status === 'error_local') {
                    mostrarModalAlerta('Aviso do Sistema', json.message, 'warning');
                } else {
                    mostrarModalAlerta('Erro de Integração SEFAZ', json.message, 'error');
                }
            } catch (err) {
                mostrarModalAlerta('Erro de Rede', 'Falha de comunicação com o servidor/Gateway.', 'error');
            } finally {
                btnSubmitKey.disabled  = false;
                btnSubmitKey.innerText = 'MANIFESTAR E BAIXAR XML';
            }
        });

        // ==========================================
        // FLUXO CONSULTA DIRETA (OPÇÃO 3)
        // ==========================================
        let fluxoCaptchaPendente        = null;
        let tentandoReconsultaAposCaptcha = false;
        let ultimoStatusPopupExtensao   = null;
        let fluxoHtmlDiretoAtivo        = false;
        let fluxoOpcao3Sucesso          = false;
        let watchdogOpcao3Timer         = null;
        let bridgeExtensaoAtivo         = false;
        let popupFallbackRef            = null;
        let consultaCompletaServidorEmAndamento = false;

        // Escuta confirmação da extensão de que o popup foi aberto
        window.addEventListener('message', (event) => {
            if (!event.data || event.data.type !== 'ZANTECH_POPUP_STATUS') return;
            ultimoStatusPopupExtensao = {
                ok: !!event.data.ok,
                detail: String(event.data.detail || '')
            };
        });

        window.addEventListener('message', (event) => {
            if (!event.data || event.data.type !== 'ZANTECH_BRIDGE_READY') return;
            bridgeExtensaoAtivo = true;
        });

        // Opcao 3: sem fallback de reconsulta.
        // O fluxo depende apenas do retorno NFE_HTML_EXTRAIDO da extensao.

        async function consultarCompletaServidorPortal(payload) {
            const res = await fetch('importar_xml.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    acao: 'consulta_completa_servidor_portal',
                    chave_acesso: payload.chave || '',
                    source_url: payload.source_url || '',
                    html: payload.html || '',
                    form_action: payload.form_action || '',
                    form_method: payload.form_method || 'POST',
                    form_fields: Array.isArray(payload.form_fields) ? payload.form_fields : [],
                    cookies: Array.isArray(payload.cookies) ? payload.cookies : [],
                    cookie_header: payload.cookie_header || '',
                    nota_cancelada: payload.nota_cancelada ? 1 : 0,
                    permitir_consulta_completa: payload.permitir_consulta_completa ? 1 : 0
                })
            });
            return res.json();
        }

        window.addEventListener('message', async (event) => {
            if (!event.data || event.data.type !== 'NFE_CONSULTA_COMPLETA_SERVIDOR') return;
            if (fluxoOpcao3Sucesso) return;
            if (!fluxoCaptchaPendente) return;

            consultaCompletaServidorEmAndamento = true;
            fluxoHtmlDiretoAtivo = true;
            if (watchdogOpcao3Timer) {
                clearTimeout(watchdogOpcao3Timer);
                watchdogOpcao3Timer = null;
            }

            const chave = (
                event.data.chave
                || (fluxoCaptchaPendente && fluxoCaptchaPendente.chave_acesso)
                || inputChaveDireta.value
                || ''
            ).replace(/\D/g, '');

            if (chave.length !== 44) {
                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Integração SEFAZ', 'A extensão não retornou a chave para consulta completa no servidor.', 'error');
                return;
            }

            setCaptchaStatus(true, 'Captcha concluido. Consultando NF-e completa no servidor com certificado do tenant...');
            btnSubmitDireta.disabled = true;
            btnSubmitDireta.innerText = 'CONSULTANDO SERVIDOR...';

            try {
                const json = await consultarCompletaServidorPortal({
                    chave,
                    source_url: event.data.source_url || '',
                    html: event.data.html || '',
                    form_action: event.data.form_action || '',
                    form_method: event.data.form_method || 'POST',
                    form_fields: event.data.form_fields || [],
                    cookies: event.data.cookies || [],
                    cookie_header: event.data.cookie_header || '',
                    nota_cancelada: !!event.data.nota_cancelada,
                    permitir_consulta_completa: !!event.data.permitir_consulta_completa
                });

                if (json.status === 'success') {
                    fluxoOpcao3Sucesso = true;
                    xmlBase64Guardado = json.xml_base64;
                    fecharPopupFallback();
                    resetarBotaoDireta();
                    fluxoCaptchaPendente = null;
                    abrirPrevia(json.dados);
                    return;
                }
                if (json.status === 'captcha_no_servidor') {
                    consultaCompletaServidorEmAndamento = false;
                    setCaptchaStatus(true, json.message || 'SEFAZ solicitou captcha novamente no servidor. Tentando concluir com a consulta resumida da janela...');
                    btnSubmitDireta.disabled = true;
                    btnSubmitDireta.innerText = 'TENTANDO RESUMIDA...';
                    try {
                        window.postMessage({ action: 'ZANTECH_FORCAR_EXTRAIR_RESUMO_AGORA' }, '*');
                    } catch (_eForceResumo) {
                    }
                    iniciarWatchdogOpcao3(
                        45000,
                        'Tempo excedido aguardando consolidacao da consulta resumida apos captcha no servidor. Tente novamente.'
                    );
                    return;
                }

                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Integração SEFAZ', json.message || 'A consulta completa no servidor nao retornou XML.', 'error');
            } catch (_err) {
                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Integração SEFAZ', 'Falha ao consultar a NF-e completa no servidor.', 'error');
            } finally {
                consultaCompletaServidorEmAndamento = false;
            }
        });

        window.addEventListener('message', (event) => {
            if (!event.data || event.data.type !== 'NFE_SUCESSO') return;
            if (fluxoOpcao3Sucesso) return;
            if (!fluxoCaptchaPendente) return;
            fecharPopupFallback();
            setCaptchaStatus(true, 'Captcha concluido. Finalizando retorno da consulta...');
            iniciarWatchdogOpcao3(
                25000,
                'Captcha concluido, mas o retorno da consulta nao chegou ao ERP. Tente novamente.'
            );
        });

        // Escuta o HTML extraído pela extensão (fluxo principal)
        window.addEventListener('message', async (event) => {
            if (!event.data || event.data.type !== 'NFE_HTML_EXTRAIDO') return;
            if (fluxoOpcao3Sucesso) return;

            if (consultaCompletaServidorEmAndamento && !!event.data.nota_cancelada) {
                setCaptchaStatus(true, 'Consulta completa em andamento no servidor. Aguarde...');
                btnSubmitDireta.disabled = true;
                btnSubmitDireta.innerText = 'CONSULTANDO SERVIDOR...';
                return;
            }

            fluxoHtmlDiretoAtivo = true;
            fecharPopupFallback();
            if (watchdogOpcao3Timer) {
                clearTimeout(watchdogOpcao3Timer);
                watchdogOpcao3Timer = null;
            }
            const previaJaAberta = (document.getElementById('modal-previa').style.display === 'flex') || !!xmlBase64Guardado;

            if (event.data.erro) {
                if (previaJaAberta) {
                    return;
                }
                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Integração SEFAZ', String(event.data.erro), 'error');
                return;
            }

            const chave = (event.data.chave || (fluxoCaptchaPendente && fluxoCaptchaPendente.chave_acesso) || '').replace(/\D/g, '');
            const html  = event.data.html || '';
            if (chave.length !== 44 || !html) {
                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Integração SEFAZ', 'A extensão não retornou os dados completos da consulta.', 'error');
                return;
            }

            setCaptchaStatus(true, 'Processando XML extraído...');
            btnSubmitDireta.disabled  = true;
            btnSubmitDireta.innerText = 'PROCESSANDO...';

            try {
                const res  = await fetch('importar_xml.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        acao: 'finalizar_html_direto',
                        chave_acesso: chave,
                        html,
                        nota_cancelada: !!event.data.nota_cancelada,
                        source_url: event.data.source_url || ''
                    })
                });
                const json = await res.json();
                if (json.status === 'success') {
                    fluxoOpcao3Sucesso = true;
                    xmlBase64Guardado = json.xml_base64;
                    fecharPopupFallback();
                    resetarBotaoDireta();
                    fluxoCaptchaPendente = null;
                    abrirPrevia(json.dados);
                } else if (json.status === 'aguardando_consulta_completa') {
                    const origemUrl = String(event.data.source_url || '');
                    if (origemUrl.includes('consultaCompleta.aspx')) {
                        setCaptchaStatus(true, 'Consulta completa detectada. Consolidando no servidor...');
                        btnSubmitDireta.disabled = true;
                        btnSubmitDireta.innerText = 'CONSOLIDANDO...';
                        try {
                            const jsonServidor = await consultarCompletaServidorPortal({
                                chave,
                                source_url: origemUrl,
                                html,
                                form_action: event.data.form_action || '',
                                form_method: event.data.form_method || 'POST',
                                form_fields: event.data.form_fields || [],
                                cookies: event.data.cookies || [],
                                cookie_header: event.data.cookie_header || '',
                                nota_cancelada: !!event.data.nota_cancelada,
                                permitir_consulta_completa: !!event.data.permitir_consulta_completa
                            });

                            if (jsonServidor.status === 'success') {
                                fluxoOpcao3Sucesso = true;
                                xmlBase64Guardado = jsonServidor.xml_base64;
                                fecharPopupFallback();
                                resetarBotaoDireta();
                                fluxoCaptchaPendente = null;
                                abrirPrevia(jsonServidor.dados);
                                return;
                            }
                        } catch (_errConsolidacao) {
                        }
                    }
                    setCaptchaStatus(true, json.message || 'Aguardando a consulta completa da NF-e...');
                    btnSubmitDireta.disabled = true;
                    btnSubmitDireta.innerText = 'AGUARDANDO CONSULTA...';
                    iniciarWatchdogOpcao3(
                        90000,
                        'A consulta completa da NF-e nao retornou dados validos. Tente novamente.'
                    );
                } else {
                    resetarBotaoDireta();
                    mostrarModalAlerta('Erro de Integração SEFAZ', json.message || 'Falha ao processar XML extraído.', 'error');
                }
            } catch (_err) {
                resetarBotaoDireta();
                mostrarModalAlerta('Erro de Rede', 'Falha ao processar o HTML extraído da consulta.', 'error');
            }
        });

        async function iniciarConsultaDireta(chave) {
            const res = await fetch('importar_xml.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ acao: 'consulta_direta_chave', chave_acesso: chave, origem_fluxo: 'opcao3' })
            });
            return res.json();
        }

        async function validarDependenciasOpcao3(chave, consentirCertificado = false) {
            const chaveLimpa = String(chave || '').replace(/\D/g, '');
            if (chaveLimpa.length !== 44) {
                throw new Error('Chave de acesso invalida para validacao das dependencias.');
            }

            const bridgeOk = await verificarBridgeExtensaoAtiva(1800);
            const body = {
                acao: 'opcao3_verificar_dependencias',
                origem_fluxo: 'opcao3',
                chave_acesso: chaveLimpa,
                extensao_ok: bridgeOk ? 1 : 0,
                consentir_certificado: consentirCertificado ? 1 : 0,
                device_id: obterDeviceIdOpcao3(),
                device_name: obterDeviceNomeOpcao3(),
            };

            const res = await fetch('importar_xml.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            });
            const json = await res.json();

            if (json.status === 'pendencias') {
                ultimaDependenciaOpcao3 = json;
                abrirModalDependenciasOpcao3(json.pendencias || [], chaveLimpa);
                return { ok: false, data: json };
            }

            if (json.status !== 'success') {
                throw new Error(json.message || 'Falha ao validar dependencias da consulta direta.');
            }

            ultimaDependenciaOpcao3 = json;
            return { ok: true, data: json };
        }

        async function executarInicioConsultaDireta(chave) {
            const chaveLimpa = String(chave || '').replace(/\D/g, '');
            if (chaveLimpa.length !== 44) {
                throw new Error('Chave de acesso invalida.');
            }

            btnSubmitDireta.disabled = true;
            btnSubmitDireta.innerText = 'ABRINDO CONSULTA...';
            setCaptchaStatus(false);
            fluxoHtmlDiretoAtivo = false;
            fluxoOpcao3Sucesso = false;

            const json = await iniciarConsultaDireta(chaveLimpa);

            if (json.status === 'success') {
                // Retornou XML direto, sem captcha
                xmlBase64Guardado = json.xml_base64;
                fecharPopupFallback();
                resetarBotaoDireta();
                abrirPrevia(json.dados);
                return;
            }

            if ((json.status === 'pending_captcha_direta' || json.status === 'pending_captcha') && json.captcha) {
                fluxoCaptchaPendente = json.captcha;

                if (!json.captcha.popup_url) {
                    throw new Error('Fluxo de captcha iniciado sem URL de popup.');
                }

                const payload = {
                    action:         'ZANTECH_ABRIR_SEFAZ',
                    url:            json.captcha.popup_url || '',
                    api_base:       json.captcha.api_base || '',
                    auth_token:     json.captcha.auth_token || '',
                    tenant_id:      json.captcha.tenant_id || null,
                    tenant_cnpj_id: json.captcha.tenant_cnpj_id || null,
                    session_id:     json.captcha.session_id || null,
                    chave_acesso:   json.captcha.chave_acesso || chaveLimpa,
                    finalizar_path: json.captcha.finalizar_path || '/nfe-importar-portal/finalizar',
                    finalizar_url:  json.captcha.finalizar_url || ''
                };

                const bridgeOk = await verificarBridgeExtensaoAtiva(1800);
                if (!bridgeOk) {
                    abrirModalDependenciasOpcao3([
                        {
                            codigo: 'extensao',
                            titulo: 'Extensão CPXB NFe Extrator não detectada',
                            descricao: 'Instale/ative a extensão no Chrome para abrir a janela assistida da SEFAZ.',
                            download_url: OPCAO3_EXTENSAO_DOWNLOAD_URL,
                        }
                    ], chaveLimpa);
                    return;
                }

                // Tenta abrir via extensão
                ultimoStatusPopupExtensao = null;
                window.postMessage(payload, '*');
                const statusPopup = await aguardarStatusPopupExtensao(4000, 150);

                if (!(statusPopup && statusPopup.ok)) {
                    const detalhe = (statusPopup && statusPopup.detail) ? String(statusPopup.detail) : 'A extensão não confirmou a abertura da janela.';
                    throw new Error(detalhe);
                }

                // Mantém o botão desabilitado e exibe status inline (sem modal)
                btnSubmitDireta.disabled  = true;
                btnSubmitDireta.innerText = 'AGUARDANDO CAPTCHA...';
                setCaptchaStatus(true, 'Resolva o captcha na janela aberta. O ERP continuará automaticamente.');
                iniciarWatchdogOpcao3(
                    180000,
                    'Tempo excedido aguardando a conclusao do captcha/consulta. Tente novamente.'
                );
                return;
            }

            if (json.status === 'error_local') {
                mostrarModalAlerta('Aviso do Sistema', json.message, 'warning');
                return;
            }

            throw new Error(json.message || 'Não foi possível iniciar a consulta direta.');
        }

        async function tentarReconsultaAposCaptcha(_chave, _tentativas = 0, _delayMs = 0) {
            // Fluxo legado desativado na Opcao 3.
            return;
        }

        formKeyDireta.addEventListener('submit', async function(e) {
            e.preventDefault();
            if (inputChaveDireta.value.length !== 44) {
                mostrarModalAlerta('Atenção', 'A Chave de Acesso deve conter exatos 44 números.', 'warning');
                return;
            }

            const chave = inputChaveDireta.value.replace(/\D/g, '');
            btnSubmitDireta.disabled  = true;
            btnSubmitDireta.innerText = 'VALIDANDO AMBIENTE...';
            setCaptchaStatus(false);
            fluxoHtmlDiretoAtivo = false;
            fluxoOpcao3Sucesso = false;
            fecharModalDependenciasOpcao3();

            try {
                const dep = await validarDependenciasOpcao3(chave, false);
                if (!dep.ok) {
                    return;
                }

                await garantirCertificadoNoDispositivoOpcao3(chave, dep.data);
                await executarInicioConsultaDireta(chave);
            } catch (_err) {
                const detalhe = (_err && _err.message) ? String(_err.message) : 'Falha de comunicação com o servidor/Gateway.';
                if (detalhe === 'CPXB_PENDING_DEP_MODAL') {
                    return;
                }
                mostrarModalAlerta('Erro de Integração SEFAZ', detalhe, 'error');
            } finally {
                // Só reseta se não estiver em modo "aguardando captcha"
                if (!fluxoCaptchaPendente || btnSubmitDireta.innerText !== 'AGUARDANDO CAPTCHA...') {
                    resetarBotaoDireta();
                }
            }
        });

        // ==========================================
        // FUNÇÕES DO MODAL DE PRÉVIA
        // ==========================================
        function dadosPreviaCompletos(dados) {
            if (!dados || typeof dados !== 'object') return false;
            const chave = String(dados.chave || '').replace(/\D/g, '');
            const jaImportada = !!dados.ja_importada;
            const cnpj = String(dados.fornecedor_cnpj || '').replace(/\D/g, '');
            const nome = String(dados.fornecedor_nome || '').trim();
            const itens = Array.isArray(dados.itens) ? dados.itens : [];
            const valor = Number(dados.valor_total || 0);

            if (jaImportada) {
                return chave.length === 44;
            }

            return cnpj.length >= 11 && nome.length > 0 && itens.length > 0 && valor > 0;
        }

        function abrirPrevia(dados) {
            if (!dadosPreviaCompletos(dados)) {
                mostrarModalAlerta(
                    'Erro de Integração SEFAZ',
                    'A consulta retornou dados incompletos da NF-e. Tente novamente em instantes.',
                    'error'
                );
                return;
            }

            const cnpjDigits = String(dados.fornecedor_cnpj || '').replace(/\D/g, '');
            const cnpjFormatado = cnpjDigits.length === 14
                ? cnpjDigits.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
                : cnpjDigits;

            document.getElementById('prev_forn_nome').value  = String(dados.fornecedor_nome || '');
            document.getElementById('prev_forn_cnpj').value  = cnpjFormatado;
            document.getElementById('prev_chave').value      = dados.chave;
            document.getElementById('prev_total').innerText  = 'R$ ' + (parseFloat(dados.valor_total || 0)).toLocaleString('pt-BR', { minimumFractionDigits: 2 });

            const statusForn = dados.fornecedor_existente ? '✅ Já cadastrado' : '⚠️ Novo fornecedor (será cadastrado)';
            document.getElementById('prev_forn_status').value = statusForn;

            const aviso       = document.getElementById('previaAviso');
            const btnFinalizar = document.getElementById('btnFinalizarImportacao');
            if (dados.ja_importada) {
                aviso.style.display = 'block';
                btnFinalizar.style.background = '#9e9e9e';
                btnFinalizar.disabled = true;
                btnFinalizar.innerText = 'NOTA JA IMPORTADA';
            } else {
                aviso.style.display = 'none';
                btnFinalizar.style.background = 'var(--success-color, #2e7d32)';
                btnFinalizar.disabled = false;
                btnFinalizar.innerText = 'FINALIZAR IMPORTAÇÃO';
            }

            document.getElementById('margemLucroGlobal').value = 30;

            const tbody = document.querySelector('#tabelaPrevia tbody');
            tbody.innerHTML = '';
            precosCustoItens = [];

            const itens = Array.isArray(dados.itens) ? dados.itens : [];
            itens.forEach((item, idx) => {
                const custo            = parseFloat(item.v_unitario);
                precosCustoItens.push(custo);
                const precoVendaInicial = custo * 1.3;

                const classe      = item.produto_existente ? 'produto-existente' : 'produto-novo';
                const icone       = item.produto_existente ? '✅' : '❌';
                const tituloStatus = item.produto_existente
                    ? (item.match_tipo === 'barcode' ? 'Cadastrado (EAN)' : 'Cadastrado (descrição)')
                    : 'Produto novo';

                tbody.innerHTML += `
                    <tr class="${classe}">
                        <td style="text-align: center;">
                            <input type="checkbox" class="item-checkbox" data-index="${idx}" checked onchange="updateSelectAllState()">
                        </td>
                        <td>
                            <span class="status-icone" title="${tituloStatus}">${icone}</span>
                            <strong>${item.descricao}</strong>
                            ${item.match_tipo === 'descricao' ? '<br><small style="color: #1565c0;">(Encontrado por descrição)</small>' : ''}
                        </td>
                        <td style="text-align: center;">${item.ncm}</td>
                        <td style="text-align: center;">${item.cfop}</td>
                        <td style="text-align: right;">${parseFloat(item.qtd).toFixed(3)} ${item.unidade}</td>
                        <td style="text-align: right;">R$ ${custo.toFixed(2)}</td>
                        <td style="text-align: right;">
                            <input type="number" class="input-preco-venda form-control"
                                   data-index="${idx}"
                                   value="${precoVendaInicial.toFixed(2)}"
                                   step="0.01" min="0"
                                   style="width: 100px; padding: 4px; text-align: right; font-weight: bold;">
                        </td>
                        <td style="text-align: right; font-weight: bold; color: var(--cpxb-blue);">R$ ${parseFloat(item.v_total).toFixed(2)}</td>
                    </tr>
                `;
            });

            if (!itens.length) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="8" style="text-align:center; padding:16px; color:#666;">
                            Nenhum item disponivel para processamento nesta consulta.
                        </td>
                    </tr>
                `;
            }

            document.getElementById('selectAllCheckbox').checked = true;
            document.getElementById('modal-previa').style.display = 'flex';
        }

        function toggleAllItens(checkbox) {
            document.querySelectorAll('.item-checkbox').forEach(cb => cb.checked = checkbox.checked);
        }

        function updateSelectAllState() {
            const all = document.querySelectorAll('.item-checkbox');
            document.getElementById('selectAllCheckbox').checked = Array.from(all).every(cb => cb.checked);
        }

        function recalcularPrecosPorMargem() {
            const margem = parseFloat(document.getElementById('margemLucroGlobal').value) || 0;
            document.querySelectorAll('.input-preco-venda').forEach(input => {
                const idx = parseInt(input.getAttribute('data-index'));
                if (!isNaN(idx) && precosCustoItens[idx] !== undefined) {
                    input.value = (precosCustoItens[idx] * (1 + margem / 100)).toFixed(2);
                }
            });
        }

        function fecharPrevia() {
            document.getElementById('modal-previa').style.display = 'none';
            xmlBase64Guardado = '';
            fluxoOpcao3Sucesso = false;
            limparFluxoOpcao3();
            resetarBotaoDireta();
        }

        async function finalizarImportacao() {
            if (!xmlBase64Guardado) {
                mostrarModalAlerta('Erro', 'Dados do XML perdidos. Tente novamente.', 'error');
                return;
            }

            const checkboxes       = document.querySelectorAll('.item-checkbox');
            const itensSelecionados = [];
            checkboxes.forEach(cb => {
                if (cb.checked) itensSelecionados.push(parseInt(cb.getAttribute('data-index')));
            });

            if (itensSelecionados.length === 0) {
                mostrarModalAlerta('Atenção', 'Selecione ao menos um item para processar.', 'warning');
                return;
            }

            const precosVenda = [];
            document.querySelectorAll('.input-preco-venda').forEach(input => precosVenda.push(parseFloat(input.value) || 0));

            const btn = document.getElementById('btnFinalizarImportacao');
            btn.disabled  = true;
            btn.innerText = 'SALVANDO NO BANCO DE DADOS...';

            try {
                const res  = await fetch('importar_xml.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        acao:              'finalizar_importacao',
                        xml_base64:        xmlBase64Guardado,
                        itens_selecionados: itensSelecionados,
                        precos_venda:       precosVenda
                    })
                });
                const json = await res.json();

                if (json.status === 'success') {
                    fecharPrevia();
                    mostrarModalAlerta('Importação Concluída!', json.message, 'success');
                    setTimeout(() => window.location.reload(), 2500);
                } else if (json.status === 'error_local') {
                    mostrarModalAlerta('Aviso do Sistema', json.message, 'warning');
                    btn.disabled  = false;
                    btn.innerText = 'FINALIZAR IMPORTAÇÃO';
                } else {
                    mostrarModalAlerta('Erro', json.message, 'error');
                    btn.disabled  = false;
                    btn.innerText = 'FINALIZAR IMPORTAÇÃO';
                }
            } catch (err) {
                mostrarModalAlerta('Erro de Rede', 'Falha ao gravar os dados no sistema.', 'error');
                btn.disabled  = false;
                btn.innerText = 'FINALIZAR IMPORTAÇÃO';
            }
        }
    </script>
</body>
</html>
