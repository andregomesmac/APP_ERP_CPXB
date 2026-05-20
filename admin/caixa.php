<?php
// Arquivo: /admin/caixa.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==========================================
// PROCESSAMENTO DE OPERAÇÕES (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    try {
        if ($acao === 'abrir_caixa') {
            $valor_abertura = (float)str_replace(['.', ','], ['', '.'], $_POST['valor_abertura']);
            $stmt = $conn->prepare("INSERT INTO caixas_turnos (empresa_id, usuario_id, data_abertura, valor_abertura, status) VALUES (?, ?, NOW(), ?, 'aberto')");
            $stmt->execute([$sessao_empresa_id, $sessao_user_id, $valor_abertura]);
            header("Location: pdv.php"); 
            exit();
        }

        if ($acao === 'lancar_movimentacao') {
            $turno_id = (int)$_POST['turno_id'];
            $tipo     = $_POST['tipo_mov'];
            $valor    = (float)str_replace(['.', ','], ['', '.'], $_POST['valor_mov']);
            $desc     = mb_strtoupper(trim($_POST['descricao']), 'UTF-8');

            $stmt = $conn->prepare("INSERT INTO caixas_movimentacoes (turno_id, tipo, valor, descricao, data_hora) VALUES (?, ?, ?, ?, NOW())");
            $stmt->execute([$turno_id, $tipo, $valor, $desc]);
            $msg_feedback = "<div class='alert-success'>Lançamento de " . strtoupper($tipo) . " registrado.</div>";
        }

        if ($acao === 'fechar_caixa') {
            $turno_id   = (int)$_POST['turno_id'];
            $v_dinheiro = (float)str_replace(['.', ','], ['', '.'], $_POST['v_dinheiro']);
            $v_cartao   = (float)str_replace(['.', ','], ['', '.'], $_POST['v_cartao']);
            $v_pix      = (float)str_replace(['.', ','], ['', '.'], $_POST['v_pix']);

            $stmt = $conn->prepare("UPDATE caixas_turnos SET data_fechamento = NOW(), valor_fechamento_dinheiro = ?, valor_fechamento_cartao = ?, valor_fechamento_pix = ?, status = 'fechado' WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$v_dinheiro, $v_cartao, $v_pix, $turno_id, $sessao_empresa_id]);
            header("Location: caixa.php?fechado=1"); 
            exit();
        }
    } catch (Exception $e) { 
        $msg_feedback = "<div class='alert-error'>Erro Crítico: " . $e->getMessage() . "</div>"; 
    }
}

// Busca turno ativo (Tenant Isolation)
$stmt = $conn->prepare("SELECT * FROM caixas_turnos WHERE empresa_id = ? AND status = 'aberto' LIMIT 1");
$stmt->execute([$sessao_empresa_id]);
$turno = $stmt->fetch(PDO::FETCH_ASSOC);

// Cálculos de Auditoria (Sistema vs Real)
$resumo = ['dinheiro' => 0, 'cartao' => 0, 'pix' => 0, 'suprimento' => 0, 'sangria' => 0];
if ($turno) {
    // 1. Vendas por modalidade durante este turno
    $sql_vendas = "SELECT forma_pagamento, SUM(valor_total) as total 
                   FROM notas_venda 
                   WHERE empresa_id = ? AND data_emissao >= ? AND status != 'cancelada' 
                   GROUP BY forma_pagamento";
    $stmt_v = $conn->prepare($sql_vendas);
    $stmt_v->execute([$sessao_empresa_id, $turno['data_abertura']]);
    while($v = $stmt_v->fetch()) {
        if (in_array($v['forma_pagamento'], ['dinheiro', 'cartao', 'pix', 'debito', 'credito'])) {
            $key = ($v['forma_pagamento'] == 'debito' || $v['forma_pagamento'] == 'credito') ? 'cartao' : $v['forma_pagamento'];
            $resumo[$key] += (float)$v['total'];
        }
    }

    // 2. Movimentações Manuais
    $stmt_m = $conn->prepare("SELECT tipo, SUM(valor) as total FROM caixas_movimentacoes WHERE turno_id = ? GROUP BY tipo");
    $stmt_m->execute([$turno['id']]);
    while($m = $stmt_m->fetch()) { $resumo[$m['tipo']] = (float)$m['total']; }

    $saldo_dinheiro_esperado = ($turno['valor_abertura'] + $resumo['dinheiro'] + $resumo['suprimento']) - $resumo['sangria'];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão de Caixa | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        /* HEADER LIMPADO P/ COMPATIBILIDADE STATUSBAR */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        /* ARQUITETURA DO CAIXA */
        .grid-caixa { display: grid; grid-template-columns: 1fr 380px; gap: 20px; align-items: start; }
        
        /* GRADES INTERNAS */
        .cards-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; margin-bottom: 25px; }
        .fechamento-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }

        .metric-card { background: #f8f9fa; padding: 15px; border-radius: 6px; border: 1px solid #dee2e6; }
        .metric-card label { font-size: 0.75rem; font-weight: bold; color: #666; text-transform: uppercase; }
        .metric-card span { display: block; font-size: 1.4rem; font-weight: 900; color: var(--cpxb-black); word-break: break-word; }
        
        .metric-card.highlight { border-left: 5px solid var(--success-color); background: #e8f5e9; grid-column: span 2; }
        .metric-card.highlight span { color: var(--success-color); font-size: 1.8rem; }
        
        .btn-fechar { background: var(--cpxb-pink); color: #fff; padding: 15px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; width: 100%; margin-top: 20px; transition: 0.3s; font-size: 1.1rem; }
        .btn-fechar:hover { background: #000; }

        /* ========================================================= */
        /* ARQUITETURA RESPONSIVA SÊNIOR                             */
        /* ========================================================= */
        @media (max-width: 992px) { 
            /* Tablet: Coloca as laterais para baixo */
            .grid-caixa { grid-template-columns: 1fr; } 
        }

        @media (max-width: 768px) {
            /* Mobile: Quebra todos os cards para 1 coluna */
            .cards-grid { grid-template-columns: 1fr; gap: 10px; }
            .metric-card.highlight { grid-column: span 1; } /* Remove o span 2 */
            
            /* Inputs de fechamento quebram pra baixo */
            .fechamento-grid { grid-template-columns: 1fr; gap: 10px; }
            
            /* Ajuste de fontes para evitar quebra de texto em telas pequenas */
            .metric-card span { font-size: 1.2rem; }
            .metric-card.highlight span { font-size: 1.5rem; }
        }

        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
            .page-header h2 { font-size: 1.5rem; }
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
        <!-- O Sidebar importa a StatusBar Inferior Globalmente -->
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <div class="page-header">
                <div>
                    <h2>Controle de Fluxo de Caixa</h2>
                    <p style="color: var(--text-muted);">Monitoramento de turnos, sangrias e conferência de valores.</p>
                </div>
            </div>

            <?php echo $msg_feedback; ?>

            <?php if (!$turno): ?>
                <!-- TELA DE ABERTURA -->
                <div class="form-panel" style="display: block; max-width: 500px; margin: 50px auto; text-align: center; border-top-width: 8px;">
                    <div style="font-size: 4rem; margin-bottom: 20px;">🏦</div>
                    <h2 style="margin-bottom: 10px;">Caixa Fechado</h2>
                    <p style="color: var(--text-muted); margin-bottom: 30px;">Informe o valor inicial (troco) para abrir o turno.</p>
                    
                    <form method="POST">
                        <input type="hidden" name="acao" value="abrir_caixa">
                        <div class="form-group" style="text-align: left;">
                            <label>Valor de Abertura (Fundo de Reserva)</label>
                            <input type="text" name="valor_abertura" class="form-control money" required placeholder="0,00" style="font-size: 1.8rem; text-align: center; font-weight: bold; color: var(--cpxb-blue);">
                        </div>
                        <button type="submit" class="btn-action" style="width: 100%; padding: 18px; font-size: 1.2rem;">INICIAR OPERAÇÕES</button>
                    </form>
                </div>
            <?php else: ?>
                <!-- TELA DE TURNO ATIVO -->
                <div class="grid-caixa">
                    <div class="form-panel" style="display: block;">
                        <div class="section-title" style="margin-top:0;">Turno em Andamento: #<?php echo $turno['id']; ?></div>
                        
                        <div class="cards-grid">
                            <div class="metric-card">
                                <label>Fundo de Abertura</label>
                                <span>R$ <?php echo number_format($turno['valor_abertura'], 2, ',', '.'); ?></span>
                            </div>
                            <div class="metric-card">
                                <label>Vendas em Dinheiro</label>
                                <span>+ R$ <?php echo number_format($resumo['dinheiro'], 2, ',', '.'); ?></span>
                            </div>
                            <div class="metric-card">
                                <label>Suprimentos (+)</label>
                                <span>+ R$ <?php echo number_format($resumo['suprimento'], 2, ',', '.'); ?></span>
                            </div>
                            <div class="metric-card">
                                <label>Sangrias (-)</label>
                                <span style="color: var(--danger-color);">- R$ <?php echo number_format($resumo['sangria'], 2, ',', '.'); ?></span>
                            </div>
                            <div class="metric-card highlight">
                                <label>Saldo Esperado em Dinheiro</label>
                                <span>R$ <?php echo number_format($saldo_dinheiro_esperado, 2, ',', '.'); ?></span>
                            </div>
                        </div>

                        <div class="section-title">Encerramento de Turno</div>
                        <p style="font-size: 0.85rem; color: #666; margin-bottom: 15px;">Conte os valores físicos e informe abaixo para fechar o caixa.</p>
                        
                        <form method="POST">
                            <input type="hidden" name="acao" value="fechar_caixa">
                            <input type="hidden" name="turno_id" value="<?php echo $turno['id']; ?>">
                            
                            <div class="fechamento-grid">
                                <div class="form-group">
                                    <label>Total Dinheiro (R$)</label>
                                    <input type="text" name="v_dinheiro" class="form-control money" required placeholder="0,00">
                                </div>
                                <div class="form-group">
                                    <label>Total Cartão (R$)</label>
                                    <input type="text" name="v_cartao" class="form-control money" required value="<?php echo number_format($resumo['cartao'], 2, ',', '.'); ?>">
                                </div>
                                <div class="form-group">
                                    <label>Total PIX (R$)</label>
                                    <input type="text" name="v_pix" class="form-control money" required value="<?php echo number_format($resumo['pix'], 2, ',', '.'); ?>">
                                </div>
                            </div>
                            <button type="submit" class="btn-fechar" onclick="return confirm('ATENÇÃO: Deseja realmente fechar o caixa agora?')">EFETUAR FECHAMENTO FISCAL</button>
                        </form>
                    </div>

                    <aside>
                        <div class="form-panel" style="display: block; border-top-color: var(--cpxb-pink);">
                            <div class="section-title" style="margin-top:0;">Movimentação Manual</div>
                            <form method="POST">
                                <input type="hidden" name="acao" value="lancar_movimentacao">
                                <input type="hidden" name="turno_id" value="<?php echo $turno['id']; ?>">
                                
                                <div class="form-group">
                                    <label>Operação</label>
                                    <select name="tipo_mov" class="form-control">
                                        <option value="sangria">SANGRIA (Retirada)</option>
                                        <option value="suprimento">SUPRIMENTO (Reforço)</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label>Valor (R$)</label>
                                    <input type="text" name="valor_mov" class="form-control money" required placeholder="0,00">
                                </div>
                                <div class="form-group">
                                    <label>Motivo</label>
                                    <input type="text" name="descricao" class="form-control uppercase" required placeholder="Ex: Pagamento de Frete" oninput="window.forcarMaiuscula(this)">
                                </div>
                                <button type="submit" class="btn-action" style="width:100%; background: var(--cpxb-pink);">LANCAR NO TURNO</button>
                            </form>
                        </div>

                        <div class="form-panel" style="display: block; border-top-color: var(--cpxb-black);">
                            <div class="section-title" style="margin-top:0;">Outros Meios (Sistema)</div>
                            <div style="display: flex; justify-content: space-between; margin-bottom: 10px;">
                                <span style="font-weight:bold;">Cartão:</span>
                                <span>R$ <?php echo number_format($resumo['cartao'], 2, ',', '.'); ?></span>
                            </div>
                            <div style="display: flex; justify-content: space-between;">
                                <span style="font-weight:bold;">PIX:</span>
                                <span>R$ <?php echo number_format($resumo['pix'], 2, ',', '.'); ?></span>
                            </div>
                        </div>
                    </aside>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        // Máscara de Moeda Robusta (Ajustada para o fechamento de caixa)
        document.querySelectorAll('.money').forEach(input => {
            input.addEventListener('input', e => {
                let v = e.target.value.replace(/\D/g, '');
                v = (v / 100).toFixed(2).replace(".", ",");
                v = v.replace(/(\d)(?=(\d{3})+(?!\d))/g, "$1.");
                e.target.value = v;
            });
            // Auto-seleção ao focar
            input.addEventListener('focus', e => e.target.select());
        });
    </script>
</body>
</html>