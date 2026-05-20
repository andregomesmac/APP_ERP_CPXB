<?php
// Importador nacional de municípios IBGE para o ERP CPXB.
// Coloque este arquivo temporariamente em /admin, execute uma vez no navegador ou CLI,
// depois remova o arquivo por segurança.

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();

function nfseNorm(string $value): string
{
    $value = mb_strtoupper(trim($value), 'UTF-8');
    $from = ['Á','À','Â','Ã','Ä','É','È','Ê','Ë','Í','Ì','Î','Ï','Ó','Ò','Ô','Õ','Ö','Ú','Ù','Û','Ü','Ç','Ñ'];
    $to   = ['A','A','A','A','A','E','E','E','E','I','I','I','I','O','O','O','O','O','U','U','U','U','C','N'];
    return str_replace($from, $to, $value);
}

$url = 'https://servicodados.ibge.gov.br/api/v1/localidades/municipios?orderBy=nome';
$json = @file_get_contents($url);
if ($json === false) {
    http_response_code(500);
    exit("Falha ao baixar municípios do IBGE. Verifique allow_url_fopen ou execute via servidor com acesso à internet.\n");
}

$municipios = json_decode($json, true);
if (!is_array($municipios)) {
    http_response_code(500);
    exit("Resposta inválida do IBGE.\n");
}

$sql = "INSERT INTO nfse_municipios (codigo_ibge, nome, nome_sem_acento, uf, regiao, ativo)
        VALUES (?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE nome = VALUES(nome), nome_sem_acento = VALUES(nome_sem_acento), uf = VALUES(uf), regiao = VALUES(regiao), ativo = 1";
$stmt = $conn->prepare($sql);

$conn->beginTransaction();
$total = 0;
foreach ($municipios as $m) {
    $codigo = (string)($m['id'] ?? '');
    $nome = mb_strtoupper((string)($m['nome'] ?? ''), 'UTF-8');
    $uf = (string)($m['microrregiao']['mesorregiao']['UF']['sigla'] ?? '');
    $regiao = (string)($m['microrregiao']['mesorregiao']['UF']['regiao']['nome'] ?? '');
    if ($codigo === '' || $nome === '' || $uf === '') continue;
    $stmt->execute([$codigo, $nome, nfseNorm($nome), $uf, $regiao]);
    $total++;
}
$conn->commit();

echo "Importação concluída. Municípios importados/atualizados: {$total}\n";
