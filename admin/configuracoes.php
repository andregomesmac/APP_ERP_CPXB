<?php
// Arquivo: /admin/configuracoes.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing)
// ==============================================================================
try {
    // Garante que a coluna de logo exista na tabela empresas
    $conn->exec("ALTER TABLE empresas ADD COLUMN logo_path VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) {
    // Ignora silenciosamente se a coluna já existir
}

try {
    // Garante que a coluna de Inscrição Municipal exista para o Módulo Fiscal
    $conn->exec("ALTER TABLE empresas ADD COLUMN inscricao_municipal VARCHAR(50) DEFAULT NULL");
} catch (PDOException $e) {
    // Ignora silenciosamente
}

try {
    // Garante que a coluna de Complemento exista para o Módulo Fiscal
    $conn->exec("ALTER TABLE empresas ADD COLUMN complemento VARCHAR(100) DEFAULT NULL");
} catch (PDOException $e) {
    // Ignora silenciosamente
}

// 1. RBAC (Role-Based Access Control) com Strict Type Protection
$nivel_usuario = isset($sessao_user_nivel) ? strtolower($sessao_user_nivel) : '';
if ($nivel_usuario !== 'admin') {
    header("Location: index.php?erro=acesso_negado");
    exit();
}

// ==========================================
// PROCESSAMENTO DE DADOS (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'salvar') {
    
    // Sanitização com Strict Types e Null Coalescing (??) para PHP 8+
    $razao_social = mb_strtoupper(trim($_POST['nome_razao_social'] ?? ''), 'UTF-8');
    $nome_fantasia = mb_strtoupper(trim($_POST['nome_fantasia'] ?? ''), 'UTF-8');
    $cnpj = preg_replace('/\D/', '', $_POST['cpf_cnpj'] ?? '');
    $inscricao_estadual = mb_strtoupper(trim($_POST['rg_inscricao_estadual'] ?? ''), 'UTF-8');
    $inscricao_municipal = mb_strtoupper(trim($_POST['inscricao_municipal'] ?? ''), 'UTF-8');
    $email = filter_var(strtolower(trim($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: null;
    $telefone = preg_replace('/\D/', '', $_POST['telefone'] ?? '');
    
    $cep = preg_replace('/\D/', '', $_POST['cep'] ?? '');
    $rua = mb_strtoupper(trim($_POST['rua'] ?? ''), 'UTF-8');
    $numero = trim($_POST['numero'] ?? '');
    $complemento = mb_strtoupper(trim($_POST['complemento'] ?? ''), 'UTF-8');
    $bairro = mb_strtoupper(trim($_POST['bairro'] ?? ''), 'UTF-8');
    $cidade = mb_strtoupper(trim($_POST['cidade'] ?? ''), 'UTF-8');
    $estado = mb_strtoupper(trim($_POST['estado'] ?? ''), 'UTF-8');

    try {
        $conn->beginTransaction();

        // 1. Busca dados atuais para gerenciar o arquivo de logo
        $stmt_current = $conn->prepare("SELECT logo_path FROM empresas WHERE id = ?");
        $stmt_current->execute([$sessao_empresa_id]);
        $empresa_atual = $stmt_current->fetch(PDO::FETCH_ASSOC);

        $sql_upd = "UPDATE empresas SET 
                    nome_razao_social = ?, nome_fantasia = ?, cpf_cnpj = ?, 
                    rg_inscricao_estadual = ?, inscricao_municipal = ?, email = ?, telefone = ?, 
                    cep = ?, rua = ?, numero = ?, complemento = ?, bairro = ?, cidade = ?, estado = ?
                    WHERE id = ?";
        
        $params = [
            $razao_social, $nome_fantasia, $cnpj, $inscricao_estadual, $inscricao_municipal,
            $email, $telefone, $cep, $rua, $numero, $complemento, $bairro, $cidade, $estado, 
            $sessao_empresa_id
        ];

        $conn->prepare($sql_upd)->execute($params);

        // 2. Processamento de Logo (Upload seguro)
        if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png'];

            if (in_array($ext, $allowed)) {
                $diretorio = __DIR__ . '/../storage/logos/';
                if (!is_dir($diretorio)) mkdir($diretorio, 0755, true);

                // Remove logo antiga se existir para não lotar o servidor
                if (!empty($empresa_atual['logo_path'])) {
                    $old_file = __DIR__ . '/../' . $empresa_atual['logo_path'];
                    if (file_exists($old_file)) unlink($old_file);
                }

                $novo_nome = 'logo_' . $sessao_empresa_id . '_' . time() . '.' . $ext;
                if (move_uploaded_file($_FILES['logo']['tmp_name'], $diretorio . $novo_nome)) {
                    $path_banco = 'storage/logos/' . $novo_nome;
                    $conn->prepare("UPDATE empresas SET logo_path = ? WHERE id = ?")->execute([$path_banco, $sessao_empresa_id]);
                }
            } else {
                $msg_feedback = "<div class='alert-error'>Formato de imagem inválido. Use JPG ou PNG.</div>";
            }
        }

        $conn->commit();
        if (empty($msg_feedback)) {
            $msg_feedback = "<div class='alert-success'>Configurações da empresa atualizadas com sucesso.</div>";
        }

    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        error_log("Erro Config Empresa: " . $e->getMessage());
        $msg_feedback = "<div class='alert-error'>Falha ao salvar configurações: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

// 3. Carregamento de Dados Atuais
$e = [];
try {
    $stmt = $conn->prepare("SELECT * FROM empresas WHERE id = ?");
    $stmt->execute([$sessao_empresa_id]);
    $e = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    $msg_feedback = "<div class='alert-error'>Falha ao carregar dados da empresa.</div>";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configurações | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }
        
        /* HEADER PADRÃO GLOBAL */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        
        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; width: 100%; text-align: center; transition: 0.3s; }
        .btn-action:hover { background: var(--cpxb-black); }
        .btn-action-auto { width: auto; }

        /* FORMULÁRIO RESPONSIVO SÊNIOR */
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; border-top: 4px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; position: relative; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-3 { grid-column: span 3; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }

        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }

        .logo-preview { width: 150px; height: 150px; border: 2px dashed #ccc; border-radius: 8px; display: flex; align-items: center; justify-content: center; overflow: hidden; margin-bottom: 10px; background: #f9f9f9; }
        .logo-preview img { max-width: 100%; max-height: 100%; object-fit: contain; }

        /* Media Queries Absolutas para Grids */
        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(2, 1fr); }
            .form-group.span-3 { grid-column: span 2; }
            .inner-grid { grid-template-columns: 1fr 1fr !important; }
            .inner-grid .span-3 { grid-column: span 2 !important; }
        }

        @media (max-width: 768px) {
            .page-header { flex-direction: column; align-items: stretch; }
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-3, .form-group.span-4 { grid-column: 1 / -1; }
            .inner-grid { grid-template-columns: 1fr !important; }
            .inner-grid .span-3 { grid-column: 1 / -1 !important; }
            .btn-action-auto { width: 100%; }
        }

        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
            .page-header h2 { font-size: 1.4rem; }
            .form-panel { padding: 15px; }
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
            <div class="page-header">
                <div>
                    <h2>Configurações da Conta e Perfil Fiscal</h2>
                    <p style="color: var(--text-muted);">Dados utilizados para emissão de documentos e identificação do sistema.</p>
                </div>
            </div>

            <?php echo $msg_feedback; ?>

            <form action="configuracoes.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="acao" value="salvar">

                <div class="form-panel" style="display: block;">
                    <div class="section-title" style="margin-top: 0;">1. Identidade e Documentação</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Logo da Empresa</label>
                            <div class="logo-preview" id="previewContainer">
                                <?php if(!empty($e['logo_path'])): ?>
                                    <img src="<?php echo BASE_URL . '/' . htmlspecialchars($e['logo_path']); ?>" alt="Logo">
                                <?php else: ?>
                                    <span style="color: #999; font-size: 0.8rem;">Sem Logo</span>
                                <?php endif; ?>
                            </div>
                            <input type="file" name="logo" class="form-control" accept="image/jpeg, image/png" style="padding: 5px;">
                        </div>

                        <div class="form-group span-3">
                            <div class="form-grid inner-grid" style="grid-template-columns: repeat(3, 1fr);">
                                <div class="form-group span-3">
                                    <label>RAZÃO SOCIAL / NOME COMPLETO *</label>
                                    <input type="text" name="nome_razao_social" class="form-control" required value="<?php echo htmlspecialchars($e['nome_razao_social'] ?? ''); ?>">
                                </div>
                                <div class="form-group span-3">
                                    <label>NOME FANTASIA</label>
                                    <input type="text" name="nome_fantasia" class="form-control" value="<?php echo htmlspecialchars($e['nome_fantasia'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label>CNPJ / CPF *</label>
                                    <input type="text" name="cpf_cnpj" class="form-control" required oninput="mascaraCpfCnpj(this)" value="<?php echo htmlspecialchars($e['cpf_cnpj'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label>INSCRIÇÃO ESTADUAL / RG</label>
                                    <input type="text" name="rg_inscricao_estadual" class="form-control" value="<?php echo htmlspecialchars($e['rg_inscricao_estadual'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label>INSCRIÇÃO MUNICIPAL</label>
                                    <input type="text" name="inscricao_municipal" class="form-control" value="<?php echo htmlspecialchars($e['inscricao_municipal'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="section-title">2. Informações de Contato</div>
                    <div class="form-grid">
                        <div class="form-group span-2">
                            <label>E-mail Corporativo *</label>
                            <input type="email" name="email" class="form-control" required value="<?php echo htmlspecialchars($e['email'] ?? ''); ?>">
                        </div>
                        <div class="form-group span-2">
                            <label>Telefone / WhatsApp</label>
                            <input type="text" name="telefone" class="form-control" oninput="mascaraTelefone(this)" value="<?php echo htmlspecialchars($e['telefone'] ?? ''); ?>">
                        </div>
                    </div>

                    <div class="section-title">3. Endereço e Localização Fiscal</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>CEP</label>
                            <input type="text" name="cep" id="cep" class="form-control" maxlength="9" oninput="mascaraCep(this)" value="<?php echo htmlspecialchars($e['cep'] ?? ''); ?>">
                        </div>
                        <div class="form-group span-2">
                            <label>Logradouro (Rua/Av)</label>
                            <input type="text" name="rua" id="rua" class="form-control" value="<?php echo htmlspecialchars($e['rua'] ?? ''); ?>">
                        </div>
                        <div class="form-group">
                            <label>Número</label>
                            <input type="text" name="numero" class="form-control" value="<?php echo htmlspecialchars($e['numero'] ?? ''); ?>">
                        </div>
                        <div class="form-group span-2">
                            <label>Complemento</label>
                            <input type="text" name="complemento" id="complemento" class="form-control" value="<?php echo htmlspecialchars($e['complemento'] ?? ''); ?>">
                        </div>
                        <div class="form-group span-2">
                            <label>Bairro</label>
                            <input type="text" name="bairro" id="bairro" class="form-control" value="<?php echo htmlspecialchars($e['bairro'] ?? ''); ?>">
                        </div>
                        <div class="form-group span-3">
                            <label>Cidade</label>
                            <input type="text" name="cidade" id="cidade" class="form-control" value="<?php echo htmlspecialchars($e['cidade'] ?? ''); ?>">
                        </div>
                        <div class="form-group">
                            <label>Estado (UF)</label>
                            <input type="text" name="estado" id="estado" class="form-control" maxlength="2" value="<?php echo htmlspecialchars($e['estado'] ?? ''); ?>">
                        </div>
                    </div>

                    <div style="margin-top: 30px;">
                        <button type="submit" class="btn-action btn-action-auto" style="padding: 15px 40px; font-size: 1.1rem; width: 100%;">ATUALIZAR DADOS DA EMPRESA</button>
                    </div>
                </div>
            </form>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        // Funções de Máscara Injetadas p/ evitar falha de dependência do app.js genérico
        function mascaraCpfCnpj(i) {
            let v = i.value.replace(/\D/g,"");
            if (v.length <= 11) {
                v = v.replace(/(\d{3})(\d)/,"$1.$2");
                v = v.replace(/(\d{3})(\d)/,"$1.$2");
                v = v.replace(/(\d{3})(\d{1,2})$/,"$1-$2");
            } else {
                v = v.replace(/^(\d{2})(\d)/,"$1.$2");
                v = v.replace(/^(\d{2})\.(\d{3})(\d)/,"$1.$2.$3");
                v = v.replace(/\.(\d{3})(\d)/,".$1/$2");
                v = v.replace(/(\d{4})(\d)/,"$1-$2");
            }
            i.value = v;
        }

        function mascaraTelefone(i) {
            let v = i.value.replace(/\D/g,"");
            v = v.replace(/^(\d{2})(\d)/g,"($1) $2");
            v = v.replace(/(\d)(\d{4})$/,"$1-$2");
            i.value = v;
        }

        function mascaraCep(i) {
            let v = i.value.replace(/\D/g,"");
            v = v.replace(/^(\d{5})(\d)/,"$1-$2");
            i.value = v;
        }

        // Integração sênior com API de CEP (ViaCEP)
        document.getElementById('cep').addEventListener('blur', function() {
            const cep = this.value.replace(/\D/g, '');
            if (cep.length === 8) {
                fetch(`https://viacep.com.br/ws/${cep}/json/`)
                .then(res => res.json())
                .then(data => {
                    if (!data.erro) {
                        document.getElementById('rua').value = data.logradouro.toUpperCase();
                        document.getElementById('bairro').value = data.bairro.toUpperCase();
                        document.getElementById('cidade').value = data.localidade.toUpperCase();
                        document.getElementById('estado').value = data.uf.toUpperCase();
                        document.querySelector('input[name="numero"]').focus();
                    }
                })
                .catch(error => console.error("Falha ao buscar CEP."));
            }
        });

        // Executa máscara nos campos ao carregar a página
        window.addEventListener('DOMContentLoaded', () => {
            const cpnjEl = document.querySelector('input[name="cpf_cnpj"]');
            if(cpnjEl && cpnjEl.value) mascaraCpfCnpj(cpnjEl);

            const telEl = document.querySelector('input[name="telefone"]');
            if(telEl && telEl.value) mascaraTelefone(telEl);

            const cepEl = document.querySelector('input[name="cep"]');
            if(cepEl && cepEl.value) mascaraCep(cepEl);
        });
    </script>
</body>
</html>