<?php
// Arquivo: /api/webhook_assinatura_cpxb.php
header('Content-Type: application/json');

require_once '../config/config.php';
require_once '../config/database.php';

// 1. Validação estrita de Segurança (Suporte híbrido Apache/Nginx)
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$hub_token = $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? '';

if ($hub_token !== HUB_AUTH_TOKEN) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'msg' => 'Acesso negado. Token de Autorizacao invalido.']);
    exit();
}

// 2. Coleta de Dados do Hub
$json = file_get_contents("php://input");
$data = json_decode($json, true);

if (!$data || !isset($data['externalReference'])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'msg' => 'Payload vazio ou JSON malformado.']);
    exit();
}

// Extração blindada do ID da empresa
$ext_ref = $data['externalReference'];
$empresa_id = 0;

if (strpos($ext_ref, '-') !== false) {
    $ref_parts = explode('-', $ext_ref);
    $empresa_id = (int)end($ref_parts);
} else {
    $empresa_id = (int)$ext_ref;
}

$evento = $data['event'] ?? '';

if ($empresa_id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'msg' => 'Referencia externa invalida ou ausente.']);
    exit();
}

try {
    $db = new Database();
    $conn = $db->getConnection();

    // 3. Lógica de Ativação e Bloqueio alinhada ao novo Schema (status_assinatura)
    if (in_array($evento, ['PAYMENT_RECEIVED', 'PAYMENT_CONFIRMED'])) {
        
        $conn->beginTransaction();
        $stmt = $conn->prepare("UPDATE empresas SET status_assinatura = 'ativo' WHERE id = ?");
        $stmt->execute([$empresa_id]);
        $conn->commit();
        
        echo json_encode(['status' => 'success', 'msg' => 'Empresa '.$empresa_id.' ativada/renovada com sucesso.']);
        
    } elseif (in_array($evento, ['PAYMENT_OVERDUE', 'SUBSCRIPTION_CANCELED'])) {
        
        $conn->beginTransaction();
        // Define se é um bloqueio temporário por falta de pagamento ou cancelamento definitivo
        $novo_status = ($evento === 'PAYMENT_OVERDUE') ? 'inadimplente' : 'cancelada';
        
        $stmt = $conn->prepare("UPDATE empresas SET status_assinatura = ? WHERE id = ?");
        $stmt->execute([$novo_status, $empresa_id]);
        $conn->commit();
        
        echo json_encode(['status' => 'suspended', 'msg' => 'Empresa '.$empresa_id.' bloqueada. Motivo: '.$novo_status]);
        
    } else {
        // Eventos periféricos não processáveis pelo ERP
        echo json_encode(['status' => 'ignored', 'msg' => 'Evento '.$evento.' ignorado pelo ERP.']);
    }

} catch (PDOException $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log("Erro Crítico Webhook CPXB: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'db_error', 'msg' => 'Erro interno no banco de dados.']);
}
?>