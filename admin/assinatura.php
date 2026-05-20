<?php
// Arquivo: /admin/assinatura.php
require_once '../config/config.php';
require_once '../config/session.php'; 
require_once '../config/database.php';
require_once '../config/functions.php';

$db = new Database();
$conn = $db->getConnection();

// 1. Roteamento de Estado (Checkout Direcionado vs Renovação Passiva)
$upgrade_plano_id = null;
if (isset($_GET['upgrade'])) {
    $upgrade_plano_id = (int)$_GET['upgrade'];
} elseif (isset($_GET['plano'])) {
    $upgrade_plano_id = (int)$_GET['plano'];
}

if ($upgrade_plano_id) {
    // MODO CHECKOUT: Ignora o plano atual do banco e injeta o plano escolhido na tela
    $stmt = $conn->prepare("
        SELECT e.id, e.nome_razao_social, e.email, e.cpf_cnpj, e.status_assinatura, 
               p.nome as plano_nome, p.valor as plano_valor, p.id as plano_id
        FROM empresas e 
        CROSS JOIN planos p 
        WHERE e.id = ? AND p.id = ?
    ");
    $stmt->execute([$sessao_empresa_id, $upgrade_plano_id]);
    $empresa = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Tratativa para erro caso mandem um ID de plano inexistente na URL
    if (!$empresa) {
        session_destroy();
        header("Location: " . BASE_URL . "/login/index.php");
        exit();
    }
    
    $ui_titulo = "Assinar o " . strtoupper($empresa['plano_nome']);
    $ui_texto = "Você está a um passo de desbloquear o acesso e os recursos deste plano.";
    $ui_icone = "🚀";
    $desc_cobranca = "Assinatura do Plano - CPXB ERP (" . $empresa['plano_nome'] . ")";
    $btn_texto = "CONFIRMAR E PAGAR";
} else {
    // MODO RENOVAÇÃO: Comportamento legado, cobra o plano atual bloqueado
    $stmt = $conn->prepare("
        SELECT e.id, e.nome_razao_social, e.email, e.cpf_cnpj, e.status_assinatura, 
               p.nome as plano_nome, p.valor as plano_valor, p.id as plano_id
        FROM empresas e 
        INNER JOIN planos p ON e.plano_id = p.id 
        WHERE e.id = ?
    ");
    $stmt->execute([$sessao_empresa_id]);
    $empresa = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$empresa) {
        session_destroy();
        header("Location: " . BASE_URL . "/login/index.php");
        exit();
    }
    
    $ui_titulo = "Assinatura Pendente";
    $ui_texto = "Identificamos que sua licença de uso está expirada ou o pagamento da mensalidade não foi detectado.";
    $ui_icone = "💳";
    $desc_cobranca = "Assinatura Mensal - CPXB ERP (" . $empresa['plano_nome'] . ")";
    $btn_texto = "PAGAR AGORA E LIBERAR ACESSO";
}

$erro_api = null;

// 2. Processamento de Cobranca (Prevenção de Duplicidade)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gerar_pagamento'])) {
    
    // O target_plan garante que o webhook do gateway saiba qual plano ativar após a compensação
    $dados_cobranca = [
        'id'           => $empresa['id'],
        'razao_social' => $empresa['nome_razao_social'],
        'email'        => $empresa['email'],
        'cnpj'         => $empresa['cpf_cnpj'],
        'target_plan'  => $empresa['plano_id']
    ];

    $valor_plano = (float)$empresa['plano_valor'];

    // Chamada ao Hub Financeiro
    $resposta = solicitarCobrancaHub($dados_cobranca, $valor_plano, $desc_cobranca);

    // Avaliação tolerante de Sucesso (Aceita 200 OK ou 201 Created)
    $http_code = isset($resposta['code']) ? (int)$resposta['code'] : 0;
    
    // Varredura extraindo a chave 'url_pagamento' padronizada pelo seu HUB
    $url_pagamento = null;
    if (isset($resposta['body']) && is_array($resposta['body'])) {
        $url_pagamento = $resposta['body']['url_pagamento'] ?? $resposta['body']['invoiceUrl'] ?? null;
    }

    if ($http_code >= 200 && $http_code <= 299 && !empty($url_pagamento)) {
        error_log("Pagamento gerado | Empresa ID: {$sessao_empresa_id} | Plano Alvo: {$empresa['plano_id']} | Link: {$url_pagamento}");
        header("Location: " . $url_pagamento);
        exit();
    } else {
        // Falha no roteamento. Exibe o dump cru para diagnóstico do JSON
        $dump = is_array($resposta) ? json_encode($resposta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : var_export($resposta, true);
        $msg_gateway = $resposta['body']['msg'] ?? 'Retorno inesperado da API ou URL de pagamento ausente no JSON.';
        
        $erro_api = "Motivo: " . htmlspecialchars($msg_gateway) . "<br><br>";
        $erro_api .= "<strong>[DEBUG RAW PAYLOAD]:</strong><br>";
        $erro_api .= "<textarea style='width:100%; height:120px; margin-top:5px; font-family:monospace; font-size:11px; background:#111; color:#0f0; padding:10px; border:none; border-radius:4px;' readonly>{$dump}</textarea>";
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão de Assinatura | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        body { background-color: var(--cpxb-black); display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; }
        
        .block-card { 
            background: var(--cpxb-white); 
            max-width: 550px; 
            width: 100%; 
            padding: 50px 40px; 
            border-radius: 12px; 
            text-align: center; 
            border-top: 8px solid var(--cpxb-pink); 
            box-shadow: 0 20px 50px rgba(0,0,0,0.4); 
        }
        
        .block-card h2 { color: var(--cpxb-blue); font-size: 2rem; font-weight: 800; margin-bottom: 15px; }
        .block-card p { color: var(--text-muted); font-size: 1.1rem; line-height: 1.5; margin-bottom: 30px; }
        
        .invoice-details { 
            background: var(--bg-light); 
            padding: 25px; 
            border-radius: 8px; 
            margin-bottom: 30px; 
            text-align: left; 
            border: 1px solid var(--border-color); 
        }
        
        .invoice-details div { margin-bottom: 8px; font-size: 0.95rem; color: #444; }
        .invoice-details strong { color: var(--cpxb-black); font-weight: 700; }
        
        .price-tag { font-size: 2rem; font-weight: 900; color: var(--cpxb-blue); display: block; margin-top: 10px; }

        .btn-pay { 
            background-color: var(--cpxb-blue); 
            color: #fff; 
            border: none; 
            padding: 20px; 
            font-size: 1.1rem; 
            font-weight: 800; 
            border-radius: 6px; 
            cursor: pointer; 
            width: 100%; 
            transition: 0.3s; 
            text-transform: uppercase;
            letter-spacing: 1px;
            box-shadow: 0 4px 15px rgba(0, 115, 194, 0.3);
        }
        .btn-pay:hover { background-color: var(--cpxb-black); transform: translateY(-2px); }
        
        .logout-link { display: inline-block; margin-top: 25px; color: var(--cpxb-pink); text-decoration: none; font-weight: bold; font-size: 0.9rem; }
        .logout-link:hover { text-decoration: underline; }
    </style>
</head>
<body>

    <div class="block-card">
        <div style="font-size: 4rem; margin-bottom: 20px;"><?php echo $ui_icone; ?></div>
        <h2><?php echo $ui_titulo; ?></h2>
        <p><?php echo $ui_texto; ?></p>
        
        <?php if($erro_api): ?>
            <div class="alert-error" style="text-align: left; font-size: 0.85rem; margin-bottom: 25px;">
                <strong>FALHA NO REDIRECIONAMENTO:</strong><br>
                <?php echo $erro_api; ?>
            </div>
        <?php endif; ?>

        <div class="invoice-details">
            <div><strong>Razão Social:</strong> <?php echo htmlspecialchars($empresa['nome_razao_social']); ?></div>
            <div><strong>Plano Selecionado:</strong> <?php echo htmlspecialchars($empresa['plano_nome']); ?></div>
            <div><strong>Valor do Investimento:</strong></div>
            <span class="price-tag">R$ <?php echo number_format($empresa['plano_valor'], 2, ',', '.'); ?></span>
        </div>

        <form method="POST">
            <button type="submit" name="gerar_pagamento" class="btn-pay"><?php echo $btn_texto; ?></button>
        </form>
        
        <p style="font-size: 0.8rem; color: #999; margin-top: 20px; margin-bottom: 0;">
            Aceitamos PIX (liberação instantânea), Boleto ou Cartão de Crédito.<br>
            O acesso aos recursos será provisionado automaticamente após a compensação.
        </p>
        
        <a href="<?php echo BASE_URL; ?>/login/logout.php" class="logout-link">Efetuar Logout ou Sair</a>
    </div>

</body>
</html>