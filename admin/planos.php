<?php
// Arquivo: /admin/planos.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();

// ==============================================================================
// ROTINA DE AUTO-REPARO E POPULAÇÃO INTELIGENTE DE PLANOS
// ==============================================================================
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS planos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nome VARCHAR(100) NOT NULL,
        valor DECIMAL(10,2) NOT NULL,
        destaque VARCHAR(255) DEFAULT NULL,
        recursos TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $stmt = $conn->query("SELECT COUNT(*) FROM planos");
    if ($stmt->fetchColumn() == 0) {
        $conn->exec("INSERT INTO planos (id, nome, valor, destaque, recursos) VALUES 
        (1, 'Starter', 97.00, 'Operação essencial rodando sem interrupções', 'PDV Frente de Caixa Avançado,Controle de Caixa e Sangrias,Gestão de Estoque e Inventário,Cadastros de Clientes/Fornecedores,Suporte Técnico Padrão'),
        (2, 'Premium', 197.00, 'Automação de negócio de ponta a ponta sem limitações', 'Tudo do plano Starter,Módulo Fiscal Completo (NFe/NFCe),Automação de XML de Compra,Controle de Ponto Eletrônico e Escalas,Suporte Técnico Prioritário (SLA 2h)')");
    } else {
        try {
            $conn->exec("ALTER TABLE planos ADD COLUMN destaque VARCHAR(255) DEFAULT NULL");
            $conn->exec("UPDATE planos SET destaque = 'Operação essencial rodando sem interrupções' WHERE id = 1");
            $conn->exec("UPDATE planos SET destaque = 'Automação de negócio de ponta a ponta sem limitações' WHERE id = 2");
        } catch (PDOException $e) {}
    }
} catch (PDOException $e) {
    die("Erro Crítico de Banco de Dados: " . htmlspecialchars($e->getMessage()));
}

// Carrega os planos do banco para renderização dinâmica
$stmt = $conn->query("SELECT * FROM planos ORDER BY valor ASC");
$planos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Identifica o plano atual do usuário para feedback visual
$plano_atual_id = isset($sessao_plano_id) ? (int)$sessao_plano_id : 0;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Escolha seu Plano | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        /* Ajustes base da estrutura herdada */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .page-header { text-align: center; margin-bottom: 50px; padding: 30px 0 10px 0; }
        .page-header h2 { color: var(--cpxb-black, #111); font-size: 2.8rem; font-weight: 900; margin-bottom: 10px; letter-spacing: -1px; }
        .page-header p { color: #666; font-size: 1.15rem; max-width: 600px; margin: 0 auto; line-height: 1.5; }

        /* ARQUITETURA DE PRECIFICAÇÃO SÊNIOR */
        .pricing-grid { 
            display: grid; 
            grid-template-columns: repeat(2, 1fr); 
            gap: 40px; 
            max-width: 950px; 
            margin: 0 auto; 
            padding-bottom: 60px; 
            align-items: center; 
        }
        
        .pricing-card { 
            background: #fff; 
            border-radius: 16px; 
            padding: 45px 35px; 
            box-shadow: 0 10px 40px rgba(0,0,0,0.06); 
            position: relative; 
            transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            border: 1px solid #eaeaea;
            display: flex;
            flex-direction: column;
            min-height: 520px;
        }
        .pricing-card:hover { transform: translateY(-5px); box-shadow: 0 15px 50px rgba(0,0,0,0.12); }
        
        /* HIGHLIGHT PREMIUM SÊNIOR */
        .pricing-card.premium-highlight { 
            border: 2px solid var(--cpxb-pink); 
            transform: scale(1.05); 
            box-shadow: 0 15px 50px rgba(216, 27, 96, 0.15); 
            background: linear-gradient(180deg, #ffffff 0%, #fffcfd 100%);
            z-index: 10;
        }
        .pricing-card.premium-highlight:hover { transform: scale(1.05) translateY(-5px); }

        .badge-popular { 
            position: absolute; 
            top: -16px; 
            left: 50%; 
            transform: translateX(-50%); 
            background: var(--cpxb-pink); 
            color: #fff; 
            padding: 6px 24px; 
            border-radius: 30px; 
            font-weight: 900; 
            font-size: 0.85rem; 
            text-transform: uppercase; 
            letter-spacing: 1.5px; 
            box-shadow: 0 4px 15px rgba(216, 27, 96, 0.4); 
            white-space: nowrap;
        }

        .plan-name { font-size: 1.5rem; font-weight: 800; color: #555; margin-bottom: 5px; text-transform: uppercase; letter-spacing: 1px; }
        .pricing-card.premium-highlight .plan-name { color: var(--cpxb-pink); }
        
        .plan-subtitle { font-size: 0.85rem; color: #777; margin-bottom: 20px; font-weight: 600; min-height: 35px; line-height: 1.3; }

        /* Tipografia de Preço Avançada */
        .plan-price-wrapper { margin-bottom: 25px; display: flex; align-items: baseline; justify-content: flex-start; }
        .plan-currency { font-size: 1.5rem; font-weight: 700; color: #888; margin-right: 5px; }
        .plan-price { font-size: 4rem; font-weight: 900; color: var(--cpxb-black); letter-spacing: -2px; line-height: 1; }
        .pricing-card.premium-highlight .plan-price { color: var(--cpxb-blue); }
        .plan-period { font-size: 1rem; color: #999; font-weight: 600; margin-left: 5px; }
        
        .plan-divider { height: 1px; background: #eee; width: 100%; margin: 10px 0 25px 0; }

        /* Lista de Recursos com SVG Nativo */
        .plan-features { list-style: none; padding: 0; margin: 0 0 30px 0; text-align: left; flex-grow: 1; }
        .plan-features li { padding: 12px 0; color: #444; font-size: 0.95rem; display: flex; align-items: flex-start; gap: 12px; line-height: 1.4; }
        
        .feat-icon { flex-shrink: 0; width: 22px; height: 22px; fill: var(--success-color, #2e7d32); margin-top: 1px; }
        .pricing-card.premium-highlight .feat-icon { fill: var(--cpxb-pink); }

        /* Item em Destaque Solicitado */
        .highlight-feature { padding-bottom: 15px !important; margin-bottom: 10px; border-bottom: 2px dashed #eee; }
        .highlight-feature span { font-weight: 900; color: var(--cpxb-black); font-size: 1.05rem; }

        /* Botões de Conversão */
        .btn-select-plan { 
            display: block; 
            width: 100%; 
            padding: 18px; 
            text-align: center; 
            background: #f4f6f8; 
            color: #333; 
            text-decoration: none; 
            font-weight: 900; 
            border-radius: 8px; 
            font-size: 1.1rem; 
            transition: all 0.3s ease; 
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border: 1px solid #ddd;
        }
        .btn-select-plan:hover { background: #e2e8f0; border-color: #cbd5e1; }
        
        /* Botão Premium Brilhante */
        .pricing-card.premium-highlight .btn-select-plan { 
            background: var(--cpxb-blue); 
            color: #fff; 
            border: none;
            box-shadow: 0 8px 20px rgba(21, 101, 192, 0.35); 
        }
        .pricing-card.premium-highlight .btn-select-plan:hover { 
            background: var(--cpxb-black); 
            transform: translateY(-2px); 
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.3); 
        }
        
        .current-plan-btn { 
            background: var(--success-color, #2e7d32) !important; 
            color: #fff !important; 
            cursor: default; 
            pointer-events: none; 
            box-shadow: none !important; 
            border: none !important;
        }

        /* SVG definitions */
        .svg-defs { display: none; }

        @media (max-width: 900px) {
            .pricing-grid { grid-template-columns: 1fr; max-width: 500px; gap: 50px; }
            .pricing-card.premium-highlight { transform: scale(1); }
            .pricing-card.premium-highlight:hover { transform: translateY(-5px); }
            .page-header h2 { font-size: 2.2rem; }
            .pricing-card { min-height: auto; }
        }
        @media (max-width: 480px) {
            .pricing-card { padding: 35px 20px; }
            .plan-price { font-size: 3.2rem; }
        }
    </style>
</head>
<body>

    <!-- Repositório de Ícones SVG -->
    <svg class="svg-defs">
        <symbol id="icon-check" viewBox="0 0 24 24">
            <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/>
        </symbol>
    </svg>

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
                <h2>Planos e Assinaturas</h2>
                <p>Automatize sua operação com as ferramentas corretas. Sem taxas ocultas, sem burocracia.</p>
            </div>

            <div class="pricing-grid">
                <?php foreach ($planos as $index => $p): 
                    $is_premium_card = ($p['id'] == 2 || $index === count($planos) - 1);
                    $is_current = ($p['id'] == $plano_atual_id);
                    
                    // SANEAMENTO E FILTRAGEM DO BANCO: Ignora vírgulas vazias (Self-healing do array)
                    $recursos_brutos = explode(',', $p['recursos']);
                    $recursos = array_filter(array_map('trim', $recursos_brutos), function($value) {
                        return $value !== '';
                    });

                    $valor_formatado = number_format($p['valor'], 0, '', ''); 
                ?>
                    <div class="pricing-card <?php echo $is_premium_card ? 'premium-highlight' : ''; ?>">
                        
                        <?php if ($is_premium_card): ?>
                            <div class="badge-popular">Recomendado 🚀</div>
                        <?php endif; ?>

                        <div class="plan-name"><?php echo htmlspecialchars($p['nome']); ?></div>
                        
                        <div class="plan-subtitle"><?php echo htmlspecialchars($p['destaque'] ?? ''); ?></div>
                        
                        <div class="plan-price-wrapper">
                            <span class="plan-currency">R$</span>
                            <span class="plan-price"><?php echo $valor_formatado; ?></span>
                            <span class="plan-period">/mês</span>
                        </div>
                        
                        <div class="plan-divider"></div>

                        <ul class="plan-features">
                            <!-- Item de Check Injetado Dinamicamente -->
                            <li class="highlight-feature">
                                <svg class="feat-icon"><use href="#icon-check"></use></svg>
                                <span><?php echo $is_premium_card ? 'Desbloqueie todas as funções' : 'Mantenha seu plano básico'; ?></span>
                            </li>
                            
                            <!-- Demais Recursos Limpos -->
                            <?php foreach ($recursos as $rec): ?>
                                <li>
                                    <svg class="feat-icon"><use href="#icon-check"></use></svg>
                                    <span><?php echo htmlspecialchars($rec); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        
                        <?php if ($is_current): ?>
                            <a href="#" class="btn-select-plan current-plan-btn">✓ SEU PLANO ATUAL</a>
                        <?php else: ?>
                            <a href="<?php echo BASE_URL; ?>/admin/assinatura.php?upgrade=<?php echo $p['id']; ?>" class="btn-select-plan">Assinar <?php echo htmlspecialchars($p['nome']); ?></a>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
</body>
</html>
