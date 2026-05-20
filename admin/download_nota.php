<?php
// Arquivo: /admin/download_nota.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$tipo = $_GET['tipo'] ?? ''; // 'pdf' ou 'xml'
$id_nota = (int)($_GET['id'] ?? 0);

if ($id_nota <= 0 || !in_array($tipo, ['pdf', 'xml'])) {
    die("Requisição inválida.");
}

$db = new Database();
$conn = $db->getConnection();

// 1. Busca a nota, os arquivos e o MODELO para saber em qual pasta procurar
$stmt = $conn->prepare("SELECT xml_path, danfe_path, modelo FROM notas_fiscais WHERE id = ? AND empresa_id = ?");
$stmt->execute([$id_nota, $sessao_empresa_id]);
$nota = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$nota) {
    die("Nota não encontrada ou sem permissão de acesso.");
}

// 2. Define a pasta raiz absoluta fora do public_html
$base_storage_dir = '/home2/hg5feb70/emissor_nf_data/storage/';

$filename = '';
$filepath_encontrado = '';
$content_type = '';

// Pega o nome do arquivo e o tipo de conteúdo (Header)
if ($tipo === 'pdf' && !empty($nota['danfe_path'])) {
    $filename = basename($nota['danfe_path']);
    $content_type = 'application/pdf';
} elseif ($tipo === 'xml' && !empty($nota['xml_path'])) {
    $filename = basename($nota['xml_path']);
    $content_type = 'application/xml';
} else {
    die("Arquivo não disponível ou não gerado para esta nota.");
}

// 3. ROTEAMENTO INTELIGENTE: Decide a subpasta com base no modelo da nota
$subpasta = in_array($nota['modelo'], ['55', '65']) ? 'nfc' : 'nfs';

// 4. Monta os caminhos possíveis (Tenta primeiro a subpasta correta, depois a raiz por segurança)
$caminho_principal = $base_storage_dir . $tipo . '/' . $subpasta . '/' . $filename;
$caminho_fallback  = $base_storage_dir . $tipo . '/' . $filename;

if (file_exists($caminho_principal)) {
    $filepath_encontrado = $caminho_principal;
} elseif (file_exists($caminho_fallback)) {
    $filepath_encontrado = $caminho_fallback;
}

// 5. Verifica se o arquivo realmente foi encontrado
if (empty($filepath_encontrado)) {
    die("<h3>Arquivo físico não localizado no servidor.</h3>
         <p>O arquivo <strong>{$filename}</strong> não foi encontrado nos seguintes diretórios:</p>
         <ul>
            <li>{$caminho_principal}</li>
            <li>{$caminho_fallback}</li>
         </ul>");
}

// 6. Força o navegador a exibir o PDF ou baixar o XML
header('Content-Description: File Transfer');
header('Content-Type: ' . $content_type);
header('Expires: 0');
header('Cache-Control: must-revalidate');
header('Pragma: public');
header('Content-Length: ' . filesize($filepath_encontrado));

if ($tipo === 'xml') {
    // Para o XML, força o comportamento de "Salvar Como..." (Download automático)
    header('Content-Disposition: attachment; filename="' . $filename . '"');
} else {
    // Para o PDF, exibe em uma nova aba do navegador (Inline para visualização)
    header('Content-Disposition: inline; filename="' . $filename . '"');
}

// Limpa o buffer e entrega o arquivo original blindado
ob_clean();
flush();
readfile($filepath_encontrado);
exit;