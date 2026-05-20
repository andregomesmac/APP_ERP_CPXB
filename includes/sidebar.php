<?php
// Arquivo: /includes/sidebar.php
$uri_atual = $_SERVER['REQUEST_URI'];

if (!function_exists('is_active')) {
    function is_active($rota, $uri_atual) {
        $path_atual = parse_url($uri_atual, PHP_URL_PATH);
        if ($rota === '/admin/') {
            return (preg_match('#/admin/(index\.php)?$#', $path_atual)) ? 'class="active-link"' : '';
        }
        return (strpos($path_atual, $rota) !== false) ? 'class="active-link"' : '';
    }
}

// Atalhos de Permissão
$is_admin = isset($sessao_user_nivel) && in_array(strtolower($sessao_user_nivel), ['admin', 'gerente']);

// Definição Lógica de Planos
$plano_atual_id = isset($sessao_plano_id) ? (int)$sessao_plano_id : 1;

// O Essencial (3) e o Premium (2) liberam módulos Fiscais e XML.
$is_essencial_ou_superior = in_array($plano_atual_id, [2, 3]);

// Apenas o Premium (2) libera módulos de RH e Ponto.
$is_premium = ($plano_atual_id === 2);

// Variáveis de Controle do Trial
$is_trial = false; 
$trial_ends_at = '';

// Consulta de Dados Críticos da Empresa: Token, Status da Assinatura e Fim do Teste
$token_unidade = 'N/D';
if (isset($sessao_empresa_id)) {
    try {
        if (!isset($conn)) {
            require_once __DIR__ . '/../config/database.php';
            $db_sidebar = new Database();
            $conn_sidebar = $db_sidebar->getConnection();
        } else {
            $conn_sidebar = $conn;
        }
        
        $stmt_emp = $conn_sidebar->prepare("SELECT token_hex, status_assinatura, data_fim_teste FROM empresas WHERE id = ? LIMIT 1");
        $stmt_emp->execute([$sessao_empresa_id]);
        $row_emp = $stmt_emp->fetch(PDO::FETCH_ASSOC);
        
        if ($row_emp) {
            if (!empty($row_emp['token_hex'])) {
                $token_unidade = $row_emp['token_hex'];
            }
            
            $status_assinatura = strtolower(trim($row_emp['status_assinatura'] ?? ''));
            
            // Trava de Negócio: Banco de dados é a fonte da verdade
            if (in_array($status_assinatura, ['ativa', 'ativo'])) {
                $is_trial = false;
            } else {
                if (!empty($row_emp['data_fim_teste'])) {
                    $is_trial = true;
                    $trial_ends_at = $row_emp['data_fim_teste'];
                    
                    // BLOQUEIO FORÇADO
                    if (strtotime($trial_ends_at) < time()) {
                        echo '<script>window.location.href="' . BASE_URL . '/login/logout.php?motivo=trial_expirado";</script>';
                        exit();
                    }
                }
            }
        }
    } catch (Exception $e) {
        // Falha silenciosa para não quebrar a UI do menu
    }
}

// Motor de Renderização de Links Padrão
if (!function_exists('renderMenuLink')) {
    function renderMenuLink($nome, $rota, $uri_atual, $requer_plano_pago, $possui_acesso, $target = '_self') {
        $active = is_active($rota, $uri_atual);
        if ($requer_plano_pago && !$possui_acesso) {
            return '<a href="#" class="locked-link" onclick="openPremiumModal(event)">' . $nome . ' <span class="lock-icon">🔒</span></a>';
        } else {
            $href = (strpos($rota, 'http') === 0 || strpos($rota, '//') === 0) ? $rota : BASE_URL . $rota;
            return '<a href="' . $href . '" target="' . $target . '" ' . $active . '>' . $nome . '</a>';
        }
    }
}
?>
<style>
    .sidebar a.active-link { border-left: 4px solid var(--cpxb-pink); color: var(--cpxb-blue); background: var(--bg-light); font-weight: bold; }
    
    /* Configuração de Acordeão / Submenu */
    .sidebar-label { 
        padding: 15px 20px 10px 20px; font-size: 0.75rem; font-weight: 800; color: #78909c; 
        text-transform: uppercase; letter-spacing: 1px; cursor: pointer; 
        display: flex; justify-content: space-between; align-items: center; user-select: none;
        transition: 0.2s;
    }
    .sidebar-label:hover { color: var(--cpxb-blue); }
    .toggle-icon { font-size: 0.6rem; transition: transform 0.3s ease; }
    .toggle-icon.open { transform: rotate(180deg); }
    
    .submenu-container { display: none; flex-direction: column; background: rgba(0,0,0,0.02); }
    .submenu-container.open { display: flex; }
    .submenu-container a { padding-left: 35px; } /* Recuo para mostrar que está dentro de uma categoria */

    /* UI de Bloqueio */
    .locked-link { color: #999 !important; display: flex; justify-content: space-between; align-items: center; opacity: 0.8; transition: 0.2s; }
    .locked-link:hover { opacity: 1; background: #fff5f5 !important; color: #c62828 !important; border-left: 4px solid #c62828 !important; }
    .lock-icon { font-size: 0.85rem; }

    /* Modal Upsell Premium */
    #modalPremiumGlobal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 99999; align-items: center; justify-content: center; }
    
    .premium-box { 
        box-sizing: border-box; background: #fff; width: 450px; max-width: 90%; 
        max-height: 90vh; overflow-y: auto; border-radius: 8px; padding: 40px 30px; 
        text-align: center; position: relative; border-top: 6px solid var(--cpxb-pink); 
        box-shadow: 0 10px 40px rgba(0,0,0,0.5); animation: popIn 0.3s ease-out forwards; 
    }
    
    .premium-box-icon { font-size: 3.5rem; margin-bottom: 10px; line-height: 1; }
    .premium-box h3 { color: var(--cpxb-blue); font-size: 1.8rem; margin-bottom: 15px; font-weight: 900; }
    .premium-box p { color: #555; margin-bottom: 30px; line-height: 1.6; font-size: 1rem; }
    .premium-close { position: absolute; top: 10px; right: 15px; font-size: 2rem; cursor: pointer; color: #aaa; border: none; background: none; font-weight: bold; line-height: 1; transition: 0.2s; z-index: 10; }
    .premium-close:hover { color: var(--cpxb-black); transform: scale(1.1); }
    .btn-upgrade { background: var(--cpxb-pink); color: #fff; padding: 18px 30px; text-decoration: none; border-radius: 6px; font-weight: 900; font-size: 1.1rem; display: block; transition: 0.3s; box-shadow: 0 5px 15px rgba(216, 27, 96, 0.3); }
    .btn-upgrade:hover { background: var(--cpxb-black); transform: translateY(-2px); }
    
    @keyframes popIn { from { transform: scale(0.9); opacity: 0; } to { transform: scale(1); opacity: 1; } }

    body { padding-bottom: 25px !important; }
    .sidebar { padding-bottom: 35px; }
    .top-bar { position: relative !important; }

    <?php if ($is_trial && !empty($trial_ends_at)): ?>
    .trial-banner-global {
        position: absolute; top: 50%; right: 20px; transform: translateY(-50%); z-index: 99;
        background: rgba(20, 20, 20, 0.95); color: #fff; padding: 5px 15px; border-radius: 30px;
        font-size: 0.8rem; font-family: monospace; align-items: center; gap: 12px;
        box-shadow: 0 4px 10px rgba(0,0,0,0.15); border: 1px solid rgba(255,255,255,0.1);
    }
    .trial-banner-global span { white-space: nowrap; }
    .trial-banner-global strong { color: var(--cpxb-pink, #d81b60); font-size: 0.9rem; }
    .btn-trial-checkout { background: var(--success-color, #2e7d32); color: #fff; text-decoration: none; padding: 4px 15px; border-radius: 20px; font-weight: 900; font-size: 0.75rem; text-transform: uppercase; transition: 0.2s; white-space: nowrap; border: 1px solid transparent; }
    .btn-trial-checkout:hover { transform: scale(1.05); box-shadow: 0 2px 8px rgba(46, 125, 50, 0.4); }

    @media (max-width: 768px) {
        .trial-banner-global { right: 10px; padding: 4px 10px; gap: 8px; }
        .trial-banner-global span { font-size: 0.7rem; }
        .trial-banner-global strong { font-size: 0.8rem; }
        .btn-trial-checkout { padding: 3px 8px; font-size: 0.65rem; }
        .trial-text-hide { display: none; }
    }
    <?php endif; ?>

    .status-bar-global { position: fixed; bottom: 0; left: 0; width: 100%; height: 25px; background: #263238; color: #b0bec5; display: flex; justify-content: space-between; align-items: center; padding: 0 20px; z-index: 9998; box-shadow: 0 -2px 5px rgba(0,0,0,0.2); box-sizing: border-box; }
    .status-bar-left { font-size: 12px; font-weight: bold; text-transform: uppercase; }
    .status-bar-left .unit-token { color: #ff5252; letter-spacing: 1px; font-family: monospace; font-size: 13px; }
    .status-bar-global-content { max-width: 60%; white-space: nowrap; font-size: 12px; text-align: right; }
    .status-bar-global strong { color: #ffffff; margin-left: 5px; }
    .status-bar-global .status-indicator { color: #66bb6a; font-weight: bold; margin-left: 10px; }

    @media (max-width: 768px) {
        .status-bar-global { padding: 0 10px; }
        .status-bar-left { font-size: 10px; }
        .status-bar-left .unit-token { font-size: 11px; }
        .status-bar-global-content { font-size: 10px; }
    }
</style>

<?php if ($is_trial && !empty($trial_ends_at)): ?>
<div class="trial-banner-global" id="trialBannerContainer" style="display: none;">
    <span>⏳ <span class="trial-text-hide">Teste expira em: </span><strong id="trialCountdownCounter">Calculando...</strong></span>
    <a href="<?php echo BASE_URL; ?>/admin/planos.php" class="btn-trial-checkout">Assinar</a>
</div>
<?php endif; ?>

<nav class="sidebar" id="sidebar">
    <div class="sidebar-header">MENU SISTEMA</div>
    
    <?php echo renderMenuLink('Dashboard', '/admin/', $uri_atual, false, true); ?>

    <!-- COMERCIAL E VENDAS -->
    <div class="sidebar-label" onclick="toggleSubmenu(this)">
        Vendas <span class="toggle-icon">▼</span>
    </div>
    <div class="submenu-container">
        <?php echo renderMenuLink('PDV Varejo (Caixa)', '/admin/pdv.php', $uri_atual, false, true); ?>
        <?php echo renderMenuLink('Pedidos de Venda (Atacado)', '/admin/pedidos.php', $uri_atual, false, true); ?>
        <?php echo renderMenuLink('Controle de Caixa', '/admin/caixa.php', $uri_atual, false, true); ?>
    </div>

    <!-- SUPRIMENTOS -->
    <div class="sidebar-label" onclick="toggleSubmenu(this)">
        Produtos <span class="toggle-icon">▼</span>
    </div>
    <div class="submenu-container">
        <?php echo renderMenuLink('Consulta de Estoque', '/admin/consulta_estoque.php', $uri_atual, false, true); ?>
        <?php if ($is_admin): ?>
            <?php echo renderMenuLink('Produtos', '/cadastro/produtos.php', $uri_atual, false, true); ?>
            <?php echo renderMenuLink('Importar XML (Compra)', '/admin/importar_xml.php', $uri_atual, true, $is_essencial_ou_superior); ?>
            <?php echo renderMenuLink('Configurações', '/admin/configuracoes_estoque.php', $uri_atual, false, true); ?>
        <?php endif; ?>
    </div>

    <!-- FINANCEIRO -->
    <?php if ($is_admin): ?>
        <div class="sidebar-label" onclick="toggleSubmenu(this)">
            Financeiro <span class="toggle-icon">▼</span>
        </div>
        <div class="submenu-container">
            <?php echo renderMenuLink('Fluxo de Caixa', '/admin/financeiro.php', $uri_atual, false, true); ?>
        </div>
    <?php endif; ?>

    <!-- CADASTROS BASE -->
    <div class="sidebar-label" onclick="toggleSubmenu(this)">
        Cadastros <span class="toggle-icon">▼</span>
    </div>
    <div class="submenu-container">
        <?php echo renderMenuLink('Clientes', '/cadastro/clientes.php', $uri_atual, false, true); ?>
        <?php if ($is_admin): ?>
            <?php echo renderMenuLink('Fornecedores', '/cadastro/fornecedores.php', $uri_atual, false, true); ?>
            <?php echo renderMenuLink('Veículos', '/cadastro/veiculos.php', $uri_atual, false, true); ?>
        <?php endif; ?>
    </div>

    <!-- FISCAL E LOGÍSTICA -->
    <div class="sidebar-label" onclick="toggleSubmenu(this)">
        Fiscal <span class="toggle-icon">▼</span>
    </div>
    <div class="submenu-container">

        <?php echo renderMenuLink('Histórico de Notas', '/admin/historico_notas.php', $uri_atual, true, $is_essencial_ou_superior); ?>
        <?php echo renderMenuLink('Emissão de NFe', '/admin/emissao_nfe.php', $uri_atual, true, $is_essencial_ou_superior); ?>
        <?php echo renderMenuLink('Emissão de NFCe', '/admin/emissao_nfce.php', $uri_atual, true, $is_essencial_ou_superior); ?>
        <?php echo renderMenuLink('Emissão de NFSe', '/admin/emissao_nfse.php', $uri_atual, true, $is_essencial_ou_superior); ?>
        <?php echo renderMenuLink('Emissão de CTe', '/admin/emissao_cte.php', $uri_atual, true, $is_essencial_ou_superior); ?>
        <?php echo renderMenuLink('Emissão de MDFe', '/admin/emissao_mdfe.php', $uri_atual, true, $is_essencial_ou_superior); ?>
        <?php echo renderMenuLink('Configuração Fiscal', '/admin/fiscal.php', $uri_atual, true, $is_essencial_ou_superior); ?>
    </div>

    <!-- ADMINISTRATIVO E RH -->
    <?php if ($is_admin): ?>
        <div class="sidebar-label" onclick="toggleSubmenu(this)">
            Administrativo e RH <span class="toggle-icon">▼</span>
        </div>
        <div class="submenu-container">
            <?php echo renderMenuLink('Colaboradores', '/cadastro/funcionarios.php', $uri_atual, false, true); ?>
            <?php echo renderMenuLink('Bater Ponto', 'https://erp.cpxb.com.br/ponto?codigo=' . urlencode($token_unidade), $uri_atual, true, $is_premium, '_blank'); ?>
            <?php echo renderMenuLink('Espelho de Ponto', '/admin/relatorio_ponto.php', $uri_atual, true, $is_premium); ?>
            <?php echo renderMenuLink('Dados da Empresa', '/admin/configuracoes.php', $uri_atual, false, true); ?>
        </div>
    <?php endif; ?>

    <a href="<?php echo BASE_URL; ?>/login/logout.php" style="color: var(--cpxb-pink); border-top: 1px solid var(--border-color); margin-top: 15px; font-weight: bold;">Sair do Sistema</a>
</nav>

<footer class="status-bar-global" id="statusBarGlobalContainer">
    <div class="status-bar-left">
        Token da Unidade: <span class="unit-token"><?php echo htmlspecialchars($token_unidade); ?></span>
    </div>
    <div class="status-bar-global-content" id="statusBarGlobalText">
        Operador Logado: <strong><?php echo htmlspecialchars($sessao_user_nome ?? 'Usuário'); ?></strong>
        <span class="status-indicator">● Online</span>
    </div>
</footer>

<div id="modalPremiumGlobal">
    <div class="premium-box">
        <button class="premium-close" onclick="closePremiumModal()">&times;</button>
        <div class="premium-box-icon">🚀</div>
        <h3>Recurso Bloqueado</h3>
        <p>Esta funcionalidade faz parte de um plano superior.<br><br>Evolua sua assinatura agora mesmo para desbloquear módulos avançados e acelerar a gestão da sua empresa.</p>
        <a href="<?php echo BASE_URL; ?>/admin/assinatura.php" class="btn-upgrade">Fazer Upgrade de Plano</a>
    </div>
</div>

<script>
    // Função para abrir e fechar os submenus
    function toggleSubmenu(elemento) {
        const submenu = elemento.nextElementSibling;
        const icone = elemento.querySelector('.toggle-icon');
        
        if (submenu.classList.contains('open')) {
            submenu.classList.remove('open');
            icone.classList.remove('open');
        } else {
            submenu.classList.add('open');
            icone.classList.add('open');
        }
    }

    // Identifica o menu ativo e já deixa a categoria dele aberta no carregamento da página
    document.addEventListener("DOMContentLoaded", function() {
        const activeLink = document.querySelector('.sidebar a.active-link');
        if (activeLink) {
            const submenu = activeLink.closest('.submenu-container');
            if (submenu) {
                submenu.classList.add('open');
                const label = submenu.previousElementSibling;
                if (label && label.classList.contains('sidebar-label')) {
                    const icone = label.querySelector('.toggle-icon');
                    if (icone) icone.classList.add('open');
                }
            }
        }
    });

    // Controle Modal Premium
    function openPremiumModal(e) {
        if(e) e.preventDefault();
        document.getElementById('modalPremiumGlobal').style.display = 'flex';
    }
    
    function closePremiumModal() {
        document.getElementById('modalPremiumGlobal').style.display = 'none';
    }

    document.getElementById('modalPremiumGlobal').addEventListener('click', function(e) {
        if (e.target === this) {
            closePremiumModal();
        }
    });

    // Responsividade da Status Bar Inferior
    function fitStatusBarGlobalText() {
        const container = document.getElementById('statusBarGlobalContainer');
        const textEl = document.getElementById('statusBarGlobalText');
        if (!container || !textEl) return;

        textEl.style.fontSize = '12px'; 
        const maxWidth = container.clientWidth * 0.50; 
        let fontSize = 12;

        while (textEl.scrollWidth > maxWidth && fontSize > 6) {
            fontSize -= 0.5;
            textEl.style.fontSize = fontSize + 'px';
        }
    }

    window.addEventListener('resize', fitStatusBarGlobalText);
    window.addEventListener('load', fitStatusBarGlobalText);

    // Motor do Cronômetro de Teste Grátis
    <?php if ($is_trial && !empty($trial_ends_at)): ?>
    window.addEventListener('DOMContentLoaded', () => {
        const header = document.querySelector('.top-bar');
        const banner = document.getElementById('trialBannerContainer');
        if (header && banner) {
            header.appendChild(banner);
            banner.style.display = 'flex'; 
        }
    });

    (function() {
        const targetDateStr = "<?php echo str_replace(' ', 'T', $trial_ends_at); ?>";
        const targetDate = new Date(targetDateStr).getTime();
        const counterEl = document.getElementById("trialCountdownCounter");
        const bannerEl = document.getElementById("trialBannerContainer");

        if (!counterEl || isNaN(targetDate)) return;

        const x = setInterval(function() {
            const now = new Date().getTime();
            const distance = targetDate - now;

            if (distance < 0) {
                clearInterval(x);
                window.location.href = "<?php echo BASE_URL; ?>/login/logout.php?motivo=trial_expirado";
                return;
            }

            const days = Math.floor(distance / (1000 * 60 * 60 * 24));
            const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
            const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
            const seconds = Math.floor((distance % (1000 * 60)) / 1000);

            let timeStr = "";
            if (days > 0) timeStr += days + "d ";
            timeStr += hours.toString().padStart(2, '0') + "h ";
            timeStr += minutes.toString().padStart(2, '0') + "m ";
            timeStr += seconds.toString().padStart(2, '0') + "s";

            counterEl.innerHTML = timeStr;
        }, 1000);
    })();
    <?php endif; ?>
</script>