<?php
/**
 * CPXB ERP - Login
 * Desenvolvido por CPXB Soluções - 100% Capixaba
 * Trabalha e Confia
 */
require_once '../config/config.php';
require_once '../config/database.php'; // Necessário para a rotina de auto-reparo

session_start();

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing) - Controle de Sessão Única
// ==============================================================================
try {
    $db = new Database();
    $conn = $db->getConnection();
    // Cria colunas para rastrear qual dispositivo está logado e quando foi a última ação
    $conn->exec("ALTER TABLE usuarios ADD COLUMN session_token VARCHAR(128) DEFAULT NULL");
    $conn->exec("ALTER TABLE usuarios ADD COLUMN ultima_atividade DATETIME DEFAULT NULL");
} catch (\Throwable $e) {
    // Ignora silenciosamente caso as colunas já existam
}

$trial_expirado = isset($_GET['trial_expirado']);

// Proteção de Rota: Se possuir sessão E NÃO estiver na tela de checkout obrigatório, pula o login
if (isset($_SESSION['user_id']) && !$trial_expirado) {
    header("Location: " . BASE_URL . "/admin/");
    exit();
}

// Captura de eventos do motor de autenticação e onboarding
$erro = isset($_GET['erro']) ? urldecode($_GET['erro']) : null;
$sucesso = isset($_GET['sucesso']) ? $_GET['sucesso'] : null;

// Gatilhos de Sessão Ativa
$sessao_ativa = isset($_GET['sessao_ativa']);
$email_tmp = isset($_GET['email']) ? htmlspecialchars($_GET['email']) : '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { background-color: var(--cpxb-black, #212121); display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; font-family: sans-serif; }
        .login-card { background: var(--cpxb-white, #ffffff); width: 100%; max-width: 400px; padding: 40px; border-radius: 8px; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 25px rgba(0,0,0,0.5); }
        .login-header { text-align: center; margin-bottom: 30px; }
        .login-header h1 { color: var(--cpxb-blue, #1565c0); font-size: 2rem; margin-bottom: 5px; font-weight: 900; }
        .login-header h1 span { color: var(--cpxb-black, #212121); }
        .login-header p { color: var(--text-muted, #666); font-size: 0.9rem; font-weight: bold; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: bold; color: var(--cpxb-black, #212121); font-size: 0.95rem; }
        .form-control { width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 1rem; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .btn-access { width: 100%; background-color: var(--cpxb-blue, #1565c0); color: white; padding: 15px; border: none; border-radius: 4px; font-size: 1.1rem; font-weight: bold; cursor: pointer; transition: background 0.3s; text-transform: uppercase; text-decoration: none; display: block; text-align: center; }
        .btn-access:hover { background-color: var(--cpxb-black, #212121); }
        
        .error-msg { background-color: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 20px; text-align: center; font-size: 0.9rem; font-weight: bold; border-left: 5px solid #c62828; }
        .success-msg { background-color: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 20px; text-align: center; font-size: 0.9rem; font-weight: bold; border-left: 5px solid #2e7d32; }
        .login-footer { text-align: center; margin-top: 25px; font-size: 0.8rem; color: var(--text-muted, #666); }

        /* Botão WhatsApp Suporte */
        .btn-whatsapp { display: inline-block; background-color: #25d366; color: white; text-decoration: none; padding: 10px 20px; border-radius: 4px; font-weight: bold; font-size: 0.9rem; margin-top: 15px; transition: 0.3s; border: none; cursor: pointer; }
        .btn-whatsapp:hover { background-color: #128c7e; transform: translateY(-2px); box-shadow: 0 4px 8px rgba(37, 211, 102, 0.3); }

        /* Estrutura Exclusiva dos Planos de Checkout */
        .plans-wrapper { display: flex; flex-direction: column; gap: 15px; margin-bottom: 20px; }
        .plan-card { border: 2px solid #ddd; border-radius: 6px; padding: 20px 15px; text-align: center; background: #fdfdfd; position: relative; }
        .plan-card.essencial { border-color: var(--cpxb-blue, #1565c0); background: #fff; }
        .plan-card.premium { border-color: var(--cpxb-pink, #d81b60); background: #fff; }
        .plan-badge { position: absolute; top: -10px; right: 15px; background: var(--cpxb-pink, #d81b60); color: #fff; font-size: 0.7rem; padding: 3px 10px; border-radius: 12px; font-weight: 900; }

        /* Botão WhatsApp mantendo o seu estilo original do footer */
        .btn-whatsapp { 
            display: inline-flex; 
            align-items: center; 
            justify-content: center;
            gap: 8px; 
            color: #ffffff; 
            text-decoration: none; 
            font-weight: bold; 
            margin-top: 10px; 
            transition: 0.3s; 
        }
        .btn-whatsapp:hover { color: #333; }
        .btn-whatsapp svg { width: 16px; height: 16px; }

        @media (max-width: 480px) { .login-card { padding: 30px 20px; } }
    </style>
</head>
<body>

    <div class="login-card">
        <div class="login-header">
            <h1>CPXB <span>ERP</span></h1>
            <p>Trabalha e Confia</p>
        </div>

        <?php if ($trial_expirado): ?>
            <div class="error-msg" style="background: #fff3e0; color: #e65100; border-left-color: #e65100;">
                O período de testes expirou.<br>Assine um plano abaixo para liberar o acesso.
            </div>

            <div class="plans-wrapper">
                <div class="plan-card">
                    <h3 style="color: #333; margin-bottom: 5px;">Starter - R$ 97</h3>
                    <p style="font-size: 0.85rem; color: #666; margin-bottom: 15px;">Gestão Base, PDV e Financeiro.</p>
                    <a href="<?php echo BASE_URL; ?>/admin/assinatura.php?plano=1" class="btn-access" style="background-color: #444; padding: 12px; font-size: 0.9rem;">Assinar Starter</a>
                </div>

                <div class="plan-card essencial">
                    <h3 style="color: var(--cpxb-blue, #1565c0); margin-bottom: 5px;">Essencial - R$ 157</h3>
                    <p style="font-size: 0.85rem; color: #666; margin-bottom: 15px;">Módulo Fiscal Completo + Automação XML.</p>
                    <a href="<?php echo BASE_URL; ?>/admin/assinatura.php?plano=3" class="btn-access" style="padding: 12px; font-size: 0.9rem;">Assinar Essencial</a>
                </div>

                <div class="plan-card premium">
                    <span class="plan-badge">RECOMENDADO</span>
                    <h3 style="color: var(--cpxb-pink, #d81b60); margin-bottom: 5px;">Premium - R$ 197</h3>
                    <p style="font-size: 0.85rem; color: #666; margin-bottom: 15px;">Tudo liberado + RH e Controle de Ponto.</p>
                    <a href="<?php echo BASE_URL; ?>/admin/assinatura.php?plano=2" class="btn-access" style="padding: 12px; background-color: var(--cpxb-pink, #d81b60); font-size: 0.9rem;">Assinar Premium</a>
                </div>
            </div>

            <a href="logout.php" style="display:block; text-align:center; color:#666; text-decoration:none; font-size:0.9rem; font-weight:bold; margin-top: 10px;">← Sair da Conta</a>

        <?php elseif ($sessao_ativa): ?>
            <div class="error-msg" style="background: #fff3e0; color: #e65100; border-left-color: #e65100; text-align: left;">
                <strong style="display:block; text-align:center; font-size: 1.1rem; margin-bottom: 10px;">⚠️ Dispositivo Conectado</strong>
                Identificamos que a conta <strong><?php echo $email_tmp; ?></strong> já possui uma sessão ativa em outro computador ou celular.
            </div>

            <form action="auth.php" method="POST">
                <input type="hidden" name="email" value="<?php echo $email_tmp; ?>">
                <input type="hidden" name="force_login" value="1">
                
                <div class="form-group">
                    <label for="senha">Confirme sua senha para encerrar o outro acesso e entrar aqui:</label>
                    <input type="password" name="senha" id="senha" class="form-control" required autofocus>
                </div>

                <div style="display: flex; gap: 10px;">
                    <a href="index.php" class="btn-access" style="background-color: #999; flex: 1; padding: 15px; font-size: 0.9rem;">Cancelar</a>
                    <button type="submit" class="btn-access" style="background-color: var(--cpxb-pink, #d81b60); flex: 2; padding: 15px; font-size: 0.9rem;">Derrubar e Entrar</button>
                </div>
            </form>

        <?php else: ?>
            <?php if ($erro): ?>
                <div class="error-msg">
                    <?php echo htmlspecialchars($erro); ?>
                </div>
            <?php endif; ?>

            <?php if ($sucesso): ?>
                <div class="success-msg">
                    Cadastro finalizado com sucesso! Acesse sua conta.
                </div>
            <?php endif; ?>

            <form action="auth.php" method="POST">
                <div class="form-group">
                    <label for="email">E-mail Corporativo</label>
                    <input type="email" name="email" id="email" class="form-control" required autofocus oninput="forcarMinuscula(this)">
                </div>
                
                <div class="form-group">
                    <label for="senha">Senha de Acesso</label>
                    <input type="password" name="senha" id="senha" class="form-control" required>
                </div>

                <button type="submit" class="btn-access">Acessar Sistema</button>
            </form>
        <?php endif; ?>

        <div class="login-footer">
            &copy; <?php echo date('Y'); ?> CPXB Soluções<br>
            Empresa 100% Capixaba<br>
            <a href="https://wa.me/5527933002128" target="_blank" class="btn-whatsapp">
                <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" fill="currentColor">
                    <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.353-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.13.57-.074 1.758-.467 2.006-1.185.248-.718.248-1.334.174-1.462-.074-.129-.272-.21-.569-.359zm-5.472 7.618c-2.033 0-4.022-.546-5.76-1.579l-.413-.244-4.286 1.125 1.144-4.175-.267-.425C1.355 15.016.8 13.044.8 10.999c0-5.074 4.126-9.2 9.2-9.2 2.458 0 4.77.959 6.51 2.701 1.739 1.741 2.698 4.054 2.697 6.51-.003 5.076-4.128 9.199-9.203 9.199z"/>
                </svg>
                Falar com Suporte
            </a>
        </div>
    </div>

    <script>
        function forcarMinuscula(input) {
            let start = input.selectionStart;
            let end = input.selectionEnd;
            input.value = input.value.toLowerCase();
            input.setSelectionRange(start, end);
        }
    </script>
</body>
</html>