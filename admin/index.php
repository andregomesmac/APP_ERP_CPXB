<?php
// Arquivo: /admin/index.php
// DASHBOARD BI COM GRID SIMÉTRICO E GATILHO DE UPSELL INTEGRADO

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ==============================================================================
// ROTINA DE AUTO-REPARO
// ==============================================================================
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS financeiro_contas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        tipo VARCHAR(20) NOT NULL,
        descricao VARCHAR(255) NOT NULL,
        valor DECIMAL(15,2) NOT NULL,
        data_vencimento DATE NOT NULL,
        data_pagamento DATE DEFAULT NULL,
        status VARCHAR(20) DEFAULT 'pendente',
        categoria VARCHAR(100) DEFAULT 'GERAL',
        forma_pagamento VARCHAR(50) DEFAULT NULL,
        origem VARCHAR(50) DEFAULT 'manual',
        vinculo_id INT DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $conn->exec("CREATE TABLE IF NOT EXISTS notas_venda (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        usuario_id INT NOT NULL,
        numero_nota INT NOT NULL,
        status VARCHAR(50) DEFAULT 'finalizada_balcao',
        valor_total DECIMAL(15,2) NOT NULL,
        forma_pagamento VARCHAR(50),
        cpf_cnpj_nota VARCHAR(20),
        data_emissao DATETIME
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) {
    die("<div style='background:#ffebee; color:#c62828; padding:20px; font-family:monospace;'>
            <strong>ERRO DE PERMISSÃO MYSQL:</strong> O usuário do banco não tem privilégios para criar tabelas.<br>
            " . $e->getMessage() . "
         </div>");
}

// ==============================================================================
// MOTOR DE BUSINESS INTELLIGENCE (Visão 360º)
// ==============================================================================
$mes_atual = date('m');
$ano_atual = date('Y');

$receitas = 0;
$despesas = 0;
$a_receber = 0;
$a_pagar = 0;

$qtd_vendas = 0;
$total_vendas = 0;

$qtd_pedidos = 0;
$total_pedidos = 0;

$qtd_fiscais = 0;
$total_fiscais = 0;

try {
    // 1. Financeiro: Receitas
    $stmt = $conn->prepare("SELECT COALESCE(SUM(valor), 0) FROM financeiro_contas WHERE empresa_id = ? AND tipo = 'receber' AND status = 'pago' AND MONTH(data_pagamento) = ? AND YEAR(data_pagamento) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $receitas = (float)$stmt->fetchColumn();

    // 2. Financeiro: Despesas
    $stmt = $conn->prepare("SELECT COALESCE(SUM(valor), 0) FROM financeiro_contas WHERE empresa_id = ? AND tipo = 'pagar' AND status = 'pago' AND MONTH(data_pagamento) = ? AND YEAR(data_pagamento) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $despesas = (float)$stmt->fetchColumn();

    // 3. Projeções: A Receber
    $stmt = $conn->prepare("SELECT COALESCE(SUM(valor), 0) FROM financeiro_contas WHERE empresa_id = ? AND tipo = 'receber' AND status = 'pendente' AND MONTH(data_vencimento) = ? AND YEAR(data_vencimento) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $a_receber = (float)$stmt->fetchColumn();

    // 4. Projeções: A Pagar
    $stmt = $conn->prepare("SELECT COALESCE(SUM(valor), 0) FROM financeiro_contas WHERE empresa_id = ? AND tipo = 'pagar' AND status = 'pendente' AND MONTH(data_vencimento) = ? AND YEAR(data_vencimento) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $a_pagar = (float)$stmt->fetchColumn();

    // 5. Comercial: Vendas Varejo (PDV / Frente de Caixa)
    $stmt = $conn->prepare("SELECT COUNT(id) as qtd, COALESCE(SUM(valor_total), 0) as total FROM notas_venda WHERE empresa_id = ? AND status IN ('finalizada_balcao', 'autorizada') AND MONTH(data_emissao) = ? AND YEAR(data_emissao) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $vendas = $stmt->fetch(PDO::FETCH_ASSOC);
    $qtd_vendas = (int)$vendas['qtd'];
    $total_vendas = (float)$vendas['total'];

    // 6. Comercial: Pedidos Atacado (B2B)
    $stmt = $conn->prepare("SELECT COUNT(id) as qtd, COALESCE(SUM(valor_total), 0) as total FROM pedidos_venda WHERE empresa_id = ? AND status IN ('aprovado', 'faturado') AND MONTH(data_emissao) = ? AND YEAR(data_emissao) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $pedidos = $stmt->fetch(PDO::FETCH_ASSOC);
    $qtd_pedidos = (int)$pedidos['qtd'];
    $total_pedidos = (float)$pedidos['total'];

    // 7. Fiscal: Faturamento SEFAZ Oficial (NFe, NFCe, NFSe)
    $stmt = $conn->prepare("SELECT COUNT(id) as qtd, COALESCE(SUM(valor_total), 0) as total FROM notas_fiscais WHERE empresa_id = ? AND status IN ('autorizada', 'emitida') AND MONTH(data_emissao) = ? AND YEAR(data_emissao) = ?");
    $stmt->execute([$sessao_empresa_id, $mes_atual, $ano_atual]);
    $fiscais = $stmt->fetch(PDO::FETCH_ASSOC);
    $qtd_fiscais = (int)$fiscais['qtd'];
    $total_fiscais = (float)$fiscais['total'];

    // Saldo
    $saldo_caixa = $receitas - $despesas;

} catch (PDOException $e) {
    die("<div style='background:#ffebee; color:#c62828; padding:20px; font-family:monospace;'>
            <strong>FALHA NA LEITURA DO BANCO DE DADOS:</strong><br>
            " . $e->getMessage() . "
         </div>");
}

// Resgata o ID do plano de forma segura
$plano_dashboard_id = isset($sessao_plano_id) ? (int)$sessao_plano_id : 1;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        /* HEADER CLEAN */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        
        /* LOGO ARREDONDADA COM CORTE PERFEITO */
        .header-logo-dash { 
            width: 38px; 
            height: 38px; 
            object-fit: cover; 
            border-radius: 50%; 
            border: 2px solid var(--cpxb-blue, #1565c0);
            background: #fff;
        }
        
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        /* BASE GRID SIMÉTRICO (3 colunas, 2 linhas no Desktop) */
        .bi-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-bottom: 30px; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }
        
        /* CARDS */
        .bi-card { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); position: relative; overflow: hidden; }
        .bi-card::before { content: ''; position: absolute; top: 0; left: 0; width: 5px; height: 100%; }
        .bi-card.blue::before { background: var(--cpxb-blue, #1565c0); }
        .bi-card.pink::before { background: var(--cpxb-pink, #d81b60); }
        .bi-card.green::before { background: var(--success-color, #2e7d32); }
        .bi-card.red::before { background: var(--danger-color, #c62828); }
        .bi-card.orange::before { background: #ff9800; }
        .bi-card.purple::before { background: #9c27b0; }
        
        .bi-card label { display: block; font-size: 0.8rem; font-weight: 800; color: #888; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 10px; }
        .bi-card .value { font-size: 2.2rem; font-weight: 900; color: var(--cpxb-black, #212121); font-family: monospace; word-break: break-word; }
        .bi-card .sub-text { font-size: 0.85rem; color: #999; margin-top: 5px; display: block; }
        
        /* WELCOME PANEL - POSICIONAMENTO ABSOLUTO PARA O SELO */
        .welcome-panel { 
            background: linear-gradient(135deg, var(--cpxb-blue, #1565c0), #0d47a1); 
            color: #fff; 
            padding: 30px; 
            border-radius: 8px; 
            margin-bottom: 30px; 
            position: relative; 
            box-shadow: 0 10px 20px rgba(21, 101, 192, 0.3); 
            min-height: 140px;
        }
        .welcome-panel-content { max-width: 70%; }
        .welcome-panel h2 { margin: 0 0 10px 0; font-size: 1.8rem; word-break: break-word; }
        .welcome-panel p { margin: 0; opacity: 0.9; }

        /* FIXAÇÃO DO SELO NO CANTO INFERIOR DIREITO COMO LINK */
        .plan-badge-wrapper {
            position: absolute;
            bottom: 25px;
            right: 30px;
            text-align: right;
            text-decoration: none;
            color: #fff;
            transition: 0.2s;
            cursor: pointer;
        }
        .plan-badge-wrapper:hover {
            transform: scale(1.05);
        }
        .badge-btn {
            display: inline-block; 
            font-size: 1.1rem; 
            background: rgba(255,255,255,0.2); 
            padding: 5px 15px; 
            border-radius: 20px; 
            margin-top: 5px;
            font-weight: bold;
            border: 1px solid rgba(255,255,255,0.4);
            transition: 0.3s;
        }
        .plan-badge-wrapper:hover .badge-btn {
            background: var(--cpxb-pink, #d81b60);
            border-color: var(--cpxb-pink, #d81b60);
            box-shadow: 0 4px 10px rgba(216, 27, 96, 0.4);
        }

        /* PROJECTIONS */
        .proj-value { font-size: 3rem; font-weight: 900; font-family: monospace; word-break: break-word; }
        
        /* MEDIA QUERIES PARA SIMETRIA RÍGIDA DO GRID */
        @media (max-width: 1100px) {
            .bi-grid { grid-template-columns: 1fr 1fr; }
        }

        @media (max-width: 768px) {
            .welcome-panel { padding: 20px; padding-bottom: 80px; }
            .welcome-panel-content { max-width: 100%; }
            .plan-badge-wrapper { bottom: 20px; right: 20px; }
            .grid-2 { grid-template-columns: 1fr; }
            .proj-value { font-size: 2.2rem; }
            .bi-card .value { font-size: 1.8rem; }
        }

        @media (max-width: 600px) {
            .bi-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
            .bi-card { padding: 15px; }
            .welcome-panel h2 { font-size: 1.5rem; }
            .proj-value { font-size: 1.8rem; }
        }
    </style>
</head>
<body>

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
            <div class="welcome-panel">
                <div class="welcome-panel-content">
                    <h2>Gestão Central da Empresa</h2>
                    <p>Métricas financeiras, comerciais e fiscais (Competência: <?php echo str_pad($mes_atual, 2, '0', STR_PAD_LEFT) . '/' . $ano_atual; ?>)</p>
                </div>
                
                <?php if ($plano_dashboard_id === 2): ?>
                    <a href="<?php echo BASE_URL; ?>/admin/assinatura.php" class="plan-badge-wrapper" title="Gerenciar Assinatura">
                        <span style="display: block; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 1px; opacity: 0.8;">Plano Atual</span>
                        <strong class="badge-btn">PREMIUM</strong>
                    </a>
                <?php elseif ($plano_dashboard_id === 3): ?>
                    <a href="#" onclick="openPremiumModal(event)" class="plan-badge-wrapper" title="Evoluir para Premium">
                        <span style="display: block; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 1px; opacity: 0.8;">Plano Atual</span>
                        <strong class="badge-btn" style="background: rgba(255,255,255,0.9); color: var(--cpxb-blue); border-color: #fff;">ESSENCIAL 🚀</strong>
                    </a>
                <?php else: ?>
                    <a href="#" onclick="openPremiumModal(event)" class="plan-badge-wrapper" title="Evoluir de Plano">
                        <span style="display: block; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 1px; opacity: 0.8;">Plano Atual</span>
                        <strong class="badge-btn" style="background: rgba(255,255,255,0.9); color: var(--cpxb-blue); border-color: #fff;">STARTER 🚀</strong>
                    </a>
                <?php endif; ?>

            </div>

            <div class="bi-grid">
                
                <div class="bi-card green">
                    <label>Receita Realizada</label>
                    <div class="value">R$ <?php echo number_format($receitas, 2, ',', '.'); ?></div>
                    <span class="sub-text">Entradas confirmadas no caixa</span>
                </div>
                <div class="bi-card red">
                    <label>Despesa Realizada</label>
                    <div class="value">R$ <?php echo number_format($despesas, 2, ',', '.'); ?></div>
                    <span class="sub-text">Saídas liquidadas</span>
                </div>
                <div class="bi-card blue">
                    <label>Saldo de Caixa</label>
                    <div class="value" style="color: <?php echo ($saldo_caixa >= 0) ? 'var(--cpxb-blue, #1565c0)' : 'var(--danger-color, #c62828)'; ?>;">
                        R$ <?php echo number_format($saldo_caixa, 2, ',', '.'); ?>
                    </div>
                    <span class="sub-text">Receitas - Despesas</span>
                </div>

                <div class="bi-card pink">
                    <label>Vendas Varejo (PDV)</label>
                    <div class="value">R$ <?php echo number_format($total_vendas, 2, ',', '.'); ?></div>
                    <span class="sub-text"><?php echo $qtd_vendas; ?> cupons finalizados no caixa</span>
                </div>
                <div class="bi-card orange">
                    <label>Pedidos Atacado (B2B)</label>
                    <div class="value">R$ <?php echo number_format($total_pedidos, 2, ',', '.'); ?></div>
                    <span class="sub-text"><?php echo $qtd_pedidos; ?> pedidos aprovados/faturados</span>
                </div>
                <div class="bi-card purple">
                    <label>Faturamento SEFAZ (Mês)</label>
                    <div class="value">R$ <?php echo number_format($total_fiscais, 2, ',', '.'); ?></div>
                    <span class="sub-text"><?php echo $qtd_fiscais; ?> NFe, NFCe e NFSe autorizadas</span>
                </div>

            </div>

            <div class="grid-2">
                <div class="form-panel" style="display: block;">
                    <h3 style="color: var(--cpxb-blue, #1565c0); margin-bottom: 20px; border-bottom: 2px solid #eee; padding-bottom: 10px;">Projeção a Receber</h3>
                    <div class="proj-value" style="color: var(--success-color, #2e7d32);">
                        R$ <?php echo number_format($a_receber, 2, ',', '.'); ?>
                    </div>
                    <p style="color: #666; margin-top: 10px; font-size: 0.9rem;">Títulos pendentes com vencimento neste mês.</p>
                </div>
                
                <div class="form-panel" style="display: block;">
                    <h3 style="color: var(--danger-color, #c62828); margin-bottom: 20px; border-bottom: 2px solid #eee; padding-bottom: 10px;">Projeção a Pagar</h3>
                    <div class="proj-value" style="color: var(--danger-color, #c62828);">
                        R$ <?php echo number_format($a_pagar, 2, ',', '.'); ?>
                    </div>
                    <p style="color: #666; margin-top: 10px; font-size: 0.9rem;">Obrigações pendentes com vencimento neste mês.</p>
                </div>
            </div>

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const oldErrorDiv = document.querySelector('.dashboard-error');
            if(oldErrorDiv) oldErrorDiv.remove();
        });
    </script>
</body>
</html>