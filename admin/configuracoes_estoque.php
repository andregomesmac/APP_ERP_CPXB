<?php
// Arquivo: /admin/configuracoes_estoque.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$is_admin = isset($sessao_user_nivel) && in_array(strtolower($sessao_user_nivel), ['admin', 'gerente']);

if (!$is_admin) {
    header("Location: index.php");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// =========================================================================================
// SELF-HEALING: Garante que a coluna de configuração existe na tabela empresas
// =========================================================================================
try {
    $conn->exec("ALTER TABLE empresas ADD COLUMN modo_inventario TINYINT(1) DEFAULT 0 COMMENT '0=Bloqueia Negativo, 1=Permite Negativo'");
} catch (Throwable $e) {
    // Ignora se a coluna já existir
}

// Salvar Configuração (API Interna)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'salvar_config') {
    header('Content-Type: application/json');
    
    // Captura o valor do checkbox. Se existir no POST, é 1. Se não, é 0.
    $permitir_negativo = isset($_POST['modo_inventario']) ? 1 : 0;
    
    try {
        $stmt = $conn->prepare("UPDATE empresas SET modo_inventario = ? WHERE id = ?");
        $stmt->execute([$permitir_negativo, $sessao_empresa_id]);
        
        exit(json_encode(['status' => 'success', 'message' => 'Configuração de estoque salva com sucesso!']));
    } catch (Exception $e) {
        exit(json_encode(['status' => 'error', 'message' => 'Falha ao salvar: ' . $e->getMessage()]));
    }
}

// Carregar Configuração Atual
$modo_inventario_ativo = false;
try {
    $stmt = $conn->prepare("SELECT modo_inventario FROM empresas WHERE id = ?");
    $stmt->execute([$sessao_empresa_id]);
    $modo_inventario_ativo = (int)$stmt->fetchColumn() === 1;
} catch (Throwable $e) {}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configurações de Estoque | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/logo.png" type="image/png">
    <style>
        .top-bar { padding: 10px 20px; background: #000000; border-bottom: 1px solid var(--border-color); }
        .top-bar-custom { display: flex; align-items: center; justify-content: space-between; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink); }
        .user-info { font-weight: bold; color: #555; font-size: 0.9rem; }
        
        /* Adicionando a estrutura de layout nativa do sistema */
        .content-wrapper { width: 95%; max-width: 1600px; margin: 0 auto; padding-top: 15px; padding-bottom: 40px; }
        
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }
        
        /* Removendo a trava do style.css global */
        .form-panel { background: #fff; padding: 30px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); max-width: 700px; margin-bottom: 30px; border-top: 5px solid var(--cpxb-blue); display: block !important; }
        
        /* Toggle Switch Sênior */
        .switch-container { display: flex; align-items: center; justify-content: space-between; background: #f4f6f8; padding: 20px; border-radius: 8px; border: 1px solid #e0e0e0; }
        .switch-info h3 { margin: 0 0 5px 0; color: #333; font-size: 1.2rem; }
        .switch-info p { margin: 0; color: #666; font-size: 0.9rem; max-width: 450px; line-height: 1.4; }
        
        .switch { position: relative; display: inline-block; width: 60px; height: 34px; flex-shrink: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #ccc; transition: .4s; border-radius: 34px; }
        .slider:before { position: absolute; content: ""; height: 26px; width: 26px; left: 4px; bottom: 4px; background-color: white; transition: .4s; border-radius: 50%; box-shadow: 0 2px 5px rgba(0,0,0,0.2); }
        
        /* Cores Ativas (Verde) */
        input:checked + .slider { background-color: var(--success-color, #2e7d32); }
        input:focus + .slider { box-shadow: 0 0 1px #2e7d32; }
        input:checked + .slider:before { transform: translateX(26px); }
        
        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 15px 30px; border: none; border-radius: 4px; font-weight: 900; font-size: 1.1rem; text-transform: uppercase; cursor: pointer; transition: 0.3s; width: 100%; margin-top: 20px; }
        .btn-action:hover { background: var(--cpxb-black); }
        
        #msg-alert { display: none; padding: 15px; border-radius: 6px; font-weight: bold; margin-top: 20px; text-align: center; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border: 1px solid #c8e6c9; }
        .alert-error { background: #ffebee; color: #c62828; border: 1px solid #ffcdd2; }
    </style>
</head>
<body>
    <header class="top-bar">
        <div class="top-bar-custom">
            <div style="display: flex; align-items: center; gap: 15px;">
                <button id="menu-toggle" class="menu-toggle">☰</button>
                <div class="brand-container">
                    <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash">
                    <div class="brand-text">CPXB <span>ERP</span></div>
                </div>
            </div>
            <div class="user-info">
                <span><?php echo htmlspecialchars($sessao_user_nome); ?> | <?php echo htmlspecialchars($sessao_empresa_nome); ?></span>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>
        
        <main class="content">
            <div class="content-wrapper">
                <div class="page-header">
                    <div>
                        <h2>Configurações de Estoque</h2>
                        <p>Gerencie as regras operacionais de suprimentos do sistema.</p>
                    </div>
                </div>

                <div class="form-panel" style="display: block;">
                    <form id="formConfig" method="POST">
                        <input type="hidden" name="acao" value="salvar_config">
                        
                        <div class="switch-container">
                            <div class="switch-info">
                                <h3>Modo Inventário (Estoque Negativo)</h3>
                                <p>Ao ativar, o PDV e os Pedidos permitirão a venda de produtos mesmo que a quantidade atual em estoque seja zero ou negativa. Útil para empresas que registram vendas antes de dar entrada nas notas de compra.</p>
                            </div>
                            <label class="switch">
                                <input type="checkbox" name="modo_inventario" value="1" <?php if($modo_inventario_ativo) echo 'checked'; ?>>
                                <span class="slider"></span>
                            </label>
                        </div>

                        <div id="msg-alert"></div>

                        <button type="button" class="btn-action" onclick="salvarConfig()">SALVAR PREFERÊNCIAS</button>
                    </form>
                </div>
            </div>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        async function salvarConfig() {
            const form = document.getElementById('formConfig');
            const data = new URLSearchParams(new FormData(form));
            const msgBox = document.getElementById('msg-alert');
            
            const btn = document.querySelector('.btn-action');
            btn.disabled = true;
            btn.innerText = 'SALVANDO...';
            
            try {
                const res = await fetch('configuracoes_estoque.php', {
                    method: 'POST',
                    body: data
                });
                const result = await res.json();
                
                msgBox.style.display = 'block';
                if (result.status === 'success') {
                    msgBox.className = 'alert-success';
                    msgBox.innerText = result.message;
                    setTimeout(() => { msgBox.style.display = 'none'; }, 3000);
                } else {
                    msgBox.className = 'alert-error';
                    msgBox.innerText = result.message;
                }
            } catch (err) {
                msgBox.style.display = 'block';
                msgBox.className = 'alert-error';
                msgBox.innerText = 'Falha de comunicação com o servidor.';
            } finally {
                btn.disabled = false;
                btn.innerText = 'SALVAR PREFERÊNCIAS';
            }
        }
    </script>
</body>
</html>