<?php
// Arquivo: /admin/fiscal.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Bloqueio de acesso: Libera para Essencial (3) e Premium (2)
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=fiscal_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// Configurações de Criptografia
$encrypt_key = defined('CRYPT_KEY') ? CRYPT_KEY : hash('sha256', 'CPXB_FALLBACK_KEY_2026', true);
$encrypt_iv  = defined('CRYPT_IV')  ? CRYPT_IV  : substr(hash('sha256', 'CPXB_FALLBACK_IV_2026', true), 0, 16);

$dir_certificados = __DIR__ . '/../storage/certificados/';
if (!is_dir($dir_certificados)) {
    mkdir($dir_certificados, 0755, true);
    file_put_contents($dir_certificados . '.htaccess', "Deny from all");
}

// ==========================================
// PROCESSAMENTO DO UPDATE (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'salvar') {
    
    $regime_tributario = (int)$_POST['regime_tributario'];
    $aliquota_icms     = (float)str_replace(['.', ','], ['', '.'], $_POST['aliquota_icms']);
    $aliquota_pis      = (float)str_replace(['.', ','], ['', '.'], $_POST['aliquota_pis']);
    $aliquota_cofins   = (float)str_replace(['.', ','], ['', '.'], $_POST['aliquota_cofins']);
    $aliquota_iss      = (float)str_replace(['.', ','], ['', '.'], $_POST['aliquota_iss']);
    $csc               = trim($_POST['csc'] ?? '');
    $id_csc            = preg_replace('/[^0-9]/', '', $_POST['id_csc'] ?? '');
    
    $prox_numero_nfe   = (int)($_POST['prox_numero_nfe'] ?? 1);
    $prox_numero_nfce  = (int)($_POST['prox_numero_nfce'] ?? 1);
    $prox_numero_nfse  = (int)($_POST['prox_numero_nfse'] ?? 1);

    try {
        $conn->beginTransaction();

        $stmt_current = $conn->prepare("SELECT certificado_pfx_path FROM configuracoes_fiscais WHERE empresa_id = ?");
        $stmt_current->execute([$sessao_empresa_id]);
        $current_config = $stmt_current->fetch();

        $sql_parts = [
            "regime_tributario=?", "aliquota_icms=?", "aliquota_pis=?", 
            "aliquota_cofins=?", "aliquota_iss=?", "csc=?", "id_csc=?",
            "prox_numero_nfe=?", "prox_numero_nfce=?", "prox_numero_nfse=?"
        ];
        
        $params = [
            $regime_tributario, $aliquota_icms, $aliquota_pis, $aliquota_cofins, $aliquota_iss, $csc, $id_csc,
            $prox_numero_nfe, $prox_numero_nfce, $prox_numero_nfse
        ];

        if (!empty($_POST['certificado_senha'])) {
            $senha_enc = openssl_encrypt($_POST['certificado_senha'], 'aes-256-cbc', $encrypt_key, 0, $encrypt_iv);
            $sql_parts[] = "certificado_senha=?";
            $params[] = $senha_enc;
        }

        if (isset($_FILES['certificado']) && $_FILES['certificado']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['certificado']['name'], PATHINFO_EXTENSION));
            
            if ($ext === 'pfx') {
                if (!empty($current_config['certificado_pfx_path'])) {
                    $old_file = __DIR__ . '/../' . $current_config['certificado_pfx_path'];
                    if (file_exists($old_file)) unlink($old_file);
                }

                $nome_arquivo = 'cert_' . $sessao_empresa_id . '_' . time() . '.pfx';
                if (move_uploaded_file($_FILES['certificado']['tmp_name'], $dir_certificados . $nome_arquivo)) {
                    $sql_parts[] = "certificado_pfx_path=?";
                    $params[] = 'storage/certificados/' . $nome_arquivo;
                }
            } else {
                throw new Exception("Extensão de arquivo inválida. Apenas .pfx é aceito.");
            }
        }

        $params[] = $sessao_empresa_id;
        $sql_final = "UPDATE configuracoes_fiscais SET " . implode(', ', $sql_parts) . " WHERE empresa_id=?";
        
        $stmt = $conn->prepare($sql_final);
        $stmt->execute($params);
        
        $conn->commit();
        $msg_feedback = "<div class='alert-success'>Configurações fiscais atualizadas com sucesso.</div>";

    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        error_log("Erro Fiscal ERP: " . $e->getMessage());
        $msg_feedback = "<div class='alert-error'>Erro ao processar atualização: " . $e->getMessage() . "</div>";
    }
}

$config = $conn->prepare("SELECT * FROM configuracoes_fiscais WHERE empresa_id = ?");
$config->execute([$sessao_empresa_id]);
$f = $config->fetch(PDO::FETCH_ASSOC);

if (!$f) {
    $conn->prepare("INSERT INTO configuracoes_fiscais (empresa_id, regime_tributario) VALUES (?, 1)")->execute([$sessao_empresa_id]);
    header("Location: fiscal.php");
    exit();
}

$tem_certificado = !empty($f['certificado_pfx_path']) && file_exists(__DIR__ . '/../' . $f['certificado_pfx_path']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configurações Fiscais | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }
        
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; }
        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; border-top: 4px solid var(--cpxb-blue, #1565c0); }
        
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; text-transform: uppercase; }
        
        .action-buttons { grid-column: 1 / -1; margin-top: 15px; border-top: 1px solid #eee; padding-top: 20px; }
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 12px 25px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-transform: uppercase; transition: 0.3s; width: auto; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action-auto { width: auto; }
        
        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828; }

        .cert-status { padding: 15px; border-radius: 6px; margin-bottom: 5px; display: flex; align-items: center; gap: 15px; font-weight: bold; }
        .cert-active { background: #e8f5e9; color: #2e7d32; border: 1px solid #a5d6a7; }
        .cert-missing { background: #fff3e0; color: #e65100; border: 1px solid #ffcc80; }

        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .btn-action { width: 100%; }
        }
        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
        }
    </style>
</head>
<body>

    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash" onerror="this.style.display='none'">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <div class="page-header">
                <h2>Parâmetros Fiscais e Tributários</h2>
                <p>Defina as regras de tributação e gerencie seu Certificado Digital A1.</p>
            </div>

            <?php echo $msg_feedback; ?>

            <div class="form-panel" style="display: block;">
                <form action="fiscal.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="acao" value="salvar">

                    <div class="form-grid">
                        <div class="section-title" style="margin-top:0;">1. Enquadramento e Impostos Padrão</div>
                        
                        <div class="form-group span-2">
                            <label>Regime de Apuração (CRT) *</label>
                            <select name="regime_tributario" class="form-control" required>
                                <option value="1" <?php echo ($f['regime_tributario'] == 1) ? 'selected' : ''; ?>>1 - Simples Nacional</option>
                                <option value="2" <?php echo ($f['regime_tributario'] == 2) ? 'selected' : ''; ?>>2 - Simples Nacional (Sublimite)</option>
                                <option value="3" <?php echo ($f['regime_tributario'] == 3) ? 'selected' : ''; ?>>3 - Regime Normal (Lucro Presumido/Real)</option>
                                <option value="4" <?php echo ($f['regime_tributario'] == 4) ? 'selected' : ''; ?>>4 - MEI (Microempreendedor Individual)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Alíquota ICMS (%)</label>
                            <input type="text" name="aliquota_icms" class="form-control" value="<?php echo number_format($f['aliquota_icms'], 2, ',', ''); ?>">
                        </div>
                        <div class="form-group">
                            <label>Alíquota ISS (%)</label>
                            <input type="text" name="aliquota_iss" class="form-control" value="<?php echo number_format($f['aliquota_iss'], 2, ',', ''); ?>">
                        </div>

                        <div class="section-title">2. Identificadores de Venda ao Consumidor (NFC-e)</div>
                        
                        <div class="form-group span-2">
                            <label>Token CSC (Produção ou Homologação)</label>
                            <input type="text" name="csc" class="form-control" value="<?php echo htmlspecialchars($f['csc'] ?? ''); ?>" placeholder="Token da SEFAZ">
                        </div>
                        <div class="form-group span-2">
                            <label>ID do Token CSC</label>
                            <input type="text" name="id_csc" class="form-control" value="<?php echo htmlspecialchars($f['id_csc'] ?? ''); ?>" placeholder="Ex: 000001">
                        </div>

                        <div class="section-title">3. Assinatura Digital (A1)</div>

                        <div class="form-group span-4">
                            <?php if($tem_certificado): ?>
                                <div class="cert-status cert-active">
                                    <span>✔ CERTIFICADO DIGITAL INSTALADO E VÁLIDO</span>
                                </div>
                            <?php else: ?>
                                <div class="cert-status cert-missing">
                                    <span>⚠ CERTIFICADO DIGITAL NÃO LOCALIZADO</span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="form-group span-2">
                            <label>Arquivo do Certificado (.pfx)</label>
                            <input type="file" name="certificado" accept=".pfx" class="form-control" style="padding: 7px;">
                            <small style="color: #888;">Envie apenas se desejar substituir o atual.</small>
                        </div>
                        
                        <div class="form-group span-2">
                            <label>Senha do Certificado</label>
                            <input type="password" name="certificado_senha" class="form-control" placeholder="<?php echo $tem_certificado ? '********' : 'Digite a senha do PFX'; ?>">
                            <small style="color: #888;">Necessária para assinar os documentos fiscais.</small>
                        </div>

                        <div class="section-title">4. Sequência e Numeração Inicial</div>
                        <div style="grid-column: 1 / -1; font-size: 0.85rem; color: #666; margin-top: -10px; margin-bottom: 10px;">
                            Informe a numeração inicial caso já emitia notas em outro sistema. O ERP assumirá este número e seguirá em ordem crescente.
                        </div>

                        <div class="form-group">
                            <label>Próximo Nº NF-e (55)</label>
                            <input type="number" name="prox_numero_nfe" class="form-control" value="<?php echo htmlspecialchars($f['prox_numero_nfe'] ?? 1); ?>" min="1" required>
                        </div>
                        <div class="form-group">
                            <label>Próximo Nº NFC-e (65)</label>
                            <input type="number" name="prox_numero_nfce" class="form-control" value="<?php echo htmlspecialchars($f['prox_numero_nfce'] ?? 1); ?>" min="1" required>
                        </div>
                        <div class="form-group span-2">
                            <label>Próximo Nº NFS-e (Serviços)</label>
                            <input type="number" name="prox_numero_nfse" class="form-control" value="<?php echo htmlspecialchars($f['prox_numero_nfse'] ?? 1); ?>" min="1" required>
                        </div>

                        <div class="action-buttons">
                            <button type="submit" class="btn-action btn-action-auto">GRAVAR PARÂMETROS FISCAIS</button>
                        </div>
                    </div>
                </form>
            </div>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
</body>
</html>