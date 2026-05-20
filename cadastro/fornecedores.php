<?php
// Arquivo: /cadastro/fornecedores.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing)
// Garante a existência da tabela de fornecedores antes de qualquer operação
// ==============================================================================
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS fornecedores (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        tipo_pessoa CHAR(1) DEFAULT 'J',
        cpf_cnpj VARCHAR(20) NOT NULL,
        nome_razao_social VARCHAR(150) NOT NULL,
        rg_inscricao_estadual VARCHAR(50) DEFAULT NULL,
        email VARCHAR(100) DEFAULT NULL,
        telefone VARCHAR(20) DEFAULT NULL,
        cep VARCHAR(10) DEFAULT NULL,
        rua VARCHAR(150) DEFAULT NULL,
        numero VARCHAR(20) DEFAULT NULL,
        bairro VARCHAR(100) DEFAULT NULL,
        cidade VARCHAR(100) DEFAULT NULL,
        estado VARCHAR(2) DEFAULT NULL,
        UNIQUE KEY unq_cpf_cnpj_empresa (cpf_cnpj, empresa_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) {
    // Ignora silenciosamente se houver alerta de privilégio, assumindo que a tabela existe
}

// ==========================================
// PROCESSAMENTO DO CRUD (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        $cpf_cnpj = preg_replace('/[^0-9]/', '', $_POST['cpf_cnpj']);
        $tipo_pessoa = (strlen($cpf_cnpj) > 11) ? 'J' : 'F';

        // Sanitização e Forçamento de Caixa
        $nome_razao_social = mb_strtoupper(trim($_POST['nome_razao_social'] ?? ''), 'UTF-8');
        $rg_inscricao_estadual = mb_strtoupper(trim($_POST['rg_inscricao_estadual'] ?? ''), 'UTF-8');
        $email = filter_var(strtolower(trim($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: null;
        $telefone = preg_replace('/[^0-9]/', '', $_POST['telefone'] ?? '');
        $cep = preg_replace('/[^0-9]/', '', $_POST['cep'] ?? '');
        $rua = mb_strtoupper(trim($_POST['rua'] ?? ''), 'UTF-8');
        $numero = mb_strtoupper(trim($_POST['numero'] ?? ''), 'UTF-8');
        $bairro = mb_strtoupper(trim($_POST['bairro'] ?? ''), 'UTF-8');
        $cidade = mb_strtoupper(trim($_POST['cidade'] ?? ''), 'UTF-8');
        $estado = mb_strtoupper(trim($_POST['estado'] ?? ''), 'UTF-8');

        try {
            if ($id) {
                // UPDATE
                $sql = "UPDATE fornecedores SET tipo_pessoa=?, cpf_cnpj=?, nome_razao_social=?, rg_inscricao_estadual=?, email=?, telefone=?, cep=?, rua=?, numero=?, bairro=?, cidade=?, estado=? WHERE id=? AND empresa_id=?";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$tipo_pessoa, $cpf_cnpj, $nome_razao_social, $rg_inscricao_estadual, $email, $telefone, $cep, $rua, $numero, $bairro, $cidade, $estado, $id, $sessao_empresa_id]);
                $msg_feedback = "<div class='alert-success'>Fornecedor atualizado com sucesso.</div>";
            } else {
                // INSERT
                $sql = "INSERT INTO fornecedores (empresa_id, tipo_pessoa, cpf_cnpj, nome_razao_social, rg_inscricao_estadual, email, telefone, cep, rua, numero, bairro, cidade, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$sessao_empresa_id, $tipo_pessoa, $cpf_cnpj, $nome_razao_social, $rg_inscricao_estadual, $email, $telefone, $cep, $rua, $numero, $bairro, $cidade, $estado]);
                $msg_feedback = "<div class='alert-success'>Fornecedor cadastrado com sucesso.</div>";
            }
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) { 
                $msg_feedback = "<div class='alert-error'>Erro: Este CPF/CNPJ já está cadastrado como fornecedor.</div>";
            } else {
                $msg_feedback = "<div class='alert-error'>Erro Crítico SQL: " . $e->getMessage() . "</div>";
            }
        }
    } elseif ($acao === 'excluir') {
        $id_excluir = (int)$_POST['id_excluir'];
        try {
            $stmt = $conn->prepare("DELETE FROM fornecedores WHERE id=? AND empresa_id=?");
            $stmt->execute([$id_excluir, $sessao_empresa_id]);
            $msg_feedback = "<div class='alert-success'>Fornecedor excluído definitivamente do sistema.</div>";
        } catch (PDOException $e) {
            $msg_feedback = "<div class='alert-error'>Erro: Este fornecedor possui notas ou vínculos e não pode ser deletado.</div>";
        }
    }
}

// ==========================================
// FILTROS DE BUSCA (GET)
// ==========================================
$filtro_nome = isset($_GET['busca_nome']) ? trim($_GET['busca_nome']) : '';
$filtro_doc  = isset($_GET['busca_doc']) ? preg_replace('/[^0-9]/', '', $_GET['busca_doc']) : '';
$filtro_tipo = isset($_GET['busca_tipo']) ? $_GET['busca_tipo'] : '';

$sql_lista = "SELECT * FROM fornecedores WHERE empresa_id = ?";
$params_lista = [$sessao_empresa_id];

if ($filtro_nome !== '') {
    $sql_lista .= " AND nome_razao_social LIKE ?";
    $params_lista[] = "%{$filtro_nome}%";
}
if ($filtro_doc !== '') {
    $sql_lista .= " AND cpf_cnpj LIKE ?";
    $params_lista[] = "%{$filtro_doc}%";
}
if ($filtro_tipo === 'F' || $filtro_tipo === 'J') {
    $sql_lista .= " AND tipo_pessoa = ?";
    $params_lista[] = $filtro_tipo;
}

$sql_lista .= " ORDER BY nome_razao_social ASC";

$fornecedores = [];
try {
    $stmt_lista = $conn->prepare($sql_lista);
    $stmt_lista->execute($params_lista);
    $fornecedores = $stmt_lista->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $msg_feedback = "<div class='alert-error'>Erro ao carregar a lista de fornecedores. Contate o suporte.</div>";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão de Fornecedores | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/logo.png" type="image/png">
    <style>
        * { box-sizing: border-box; }
        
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
        .btn-clear { background: #cfd8dc; color: #455a64; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-decoration: none; display: inline-block; text-align: center; transition: 0.3s; }
        .btn-clear:hover { background: #b0bec5; }
        
        .btn-danger { background: var(--cpxb-pink); color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; font-weight: bold; }
        .btn-edit { background: #2e7d32; color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; margin-right: 5px; font-weight: bold; }
        
        /* FILTROS E BUSCA */
        .filter-panel { background: #fdfdfd; padding: 20px; border-radius: 8px; border: 1px solid #eceff1; margin-bottom: 20px; }
        .filter-grid { display: grid; grid-template-columns: 2fr 1fr 1fr auto auto; gap: 10px; align-items: end; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { font-size: 0.85rem; font-weight: bold; color: #666; margin-bottom: 5px; }

        /* TABELA COM SCROLL VERTICAL LIMITADO (400px) */
        .table-responsive { 
            width: 100%; 
            max-height: 400px;
            overflow-y: auto;
            overflow-x: auto; 
            background: #fff; 
            border-radius: 8px; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.05); 
        }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        
        /* Cabeçalho Sticky para acompanhar o Scroll */
        .data-table th { 
            position: sticky; 
            top: 0; 
            z-index: 10; 
            background: var(--cpxb-black); 
            color: var(--cpxb-white); 
            font-size: 0.9rem; 
            text-transform: uppercase; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.1); 
        }
        .data-table tr:hover td { background: #f9f9f9; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; display: none; border-top: 4px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; position: relative; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .uppercase { text-transform: uppercase; }
        .lowercase { text-transform: lowercase; }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }
        .action-buttons { grid-column: 1 / -1; display: flex; gap: 10px; margin-top: 15px; border-top: 1px solid #eee; padding-top: 15px; }

        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }
        
        .loading-info { font-size: 0.8rem; color: var(--cpxb-blue); display: none; margin-top: 5px; font-weight: bold; }

        /* Media Queries para Responsividade Sênior */
        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(2, 1fr); }
        }

        @media (max-width: 768px) {
            .page-header { flex-direction: column; align-items: stretch; }
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .action-buttons { flex-direction: column; }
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
        <!-- Sidebar injeta a StatusBar Globalmente -->
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <?php echo $msg_feedback; ?>

            <div class="page-header">
                <h2>Gestão de Fornecedores</h2>
                <button class="btn-action btn-action-auto" onclick="novoFornecedor()">+ Novo Fornecedor</button>
            </div>

            <div class="form-panel" id="formPanel">
                <form action="fornecedores.php" method="POST" id="formFornecedor">
                    <input type="hidden" name="acao" value="salvar">
                    <input type="hidden" name="id" id="fornecedor_id" value="">

                    <div class="form-grid">
                        <div class="section-title">Dados de Identificação</div>
                        
                        <div class="form-group span-2">
                            <label>CPF ou CNPJ *</label>
                            <input type="text" name="cpf_cnpj" id="cpf_cnpj" class="form-control" required oninput="mascaraCpfCnpj(this)" onblur="buscarDadosCNPJ(this.value)">
                            <span class="loading-info" id="cnpjStatus">Consultando Receita Federal...</span>
                        </div>
                        
                        <div class="form-group span-2">
                            <label>Razão Social / Nome Completo *</label>
                            <input type="text" name="nome_razao_social" id="nome_razao_social" class="form-control uppercase" required maxlength="150" oninput="forcarMaiuscula(this)">
                        </div>

                        <div class="form-group span-2">
                            <label>RG / Inscrição Estadual (IE)</label>
                            <input type="text" name="rg_inscricao_estadual" id="rg_inscricao_estadual" class="form-control uppercase" maxlength="20" oninput="forcarMaiuscula(this)">
                        </div>

                        <div class="form-group">
                            <label>E-mail</label>
                            <input type="email" name="email" id="email" class="form-control lowercase" maxlength="100" oninput="forcarMinuscula(this)">
                        </div>

                        <div class="form-group">
                            <label>Telefone / WhatsApp</label>
                            <input type="text" name="telefone" id="telefone" class="form-control" maxlength="15" oninput="mascaraTelefone(this)">
                        </div>

                        <div class="section-title">Endereço Completo</div>
                        
                        <div class="form-group">
                            <label>CEP</label>
                            <input type="text" name="cep" id="cep" class="form-control" maxlength="9" oninput="mascaraCEP(this)" onblur="buscarCEP(this.value)">
                            <span class="loading-info" id="cepStatus">Buscando endereço...</span>
                        </div>
                        
                        <div class="form-group span-2">
                            <label>Rua / Logradouro</label>
                            <input type="text" name="rua" id="rua" class="form-control uppercase" maxlength="150" oninput="forcarMaiuscula(this)">
                        </div>
                        
                        <div class="form-group">
                            <label>Número</label>
                            <input type="text" name="numero" id="numero" class="form-control uppercase" maxlength="20" oninput="forcarMaiuscula(this)">
                        </div>
                        
                        <div class="form-group span-2">
                            <label>Bairro</label>
                            <input type="text" name="bairro" id="bairro" class="form-control uppercase" maxlength="100" oninput="forcarMaiuscula(this)">
                        </div>
                        
                        <div class="form-group span-2">
                            <label>Cidade</label>
                            <input type="text" name="cidade" id="cidade" class="form-control uppercase" maxlength="100" oninput="forcarMaiuscula(this)">
                        </div>
                        
                        <div class="form-group span-2">
                            <label>Estado (UF)</label>
                            <input type="text" name="estado" id="estado" class="form-control uppercase" maxlength="2" oninput="forcarMaiuscula(this)">
                        </div>

                        <div class="action-buttons">
                            <button type="submit" class="btn-action">Salvar Fornecedor</button>
                            <button type="button" class="btn-action" style="background: #999;" onclick="fecharForm()">Cancelar</button>
                        </div>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>CNPJ / CPF</th>
                            <th>Fornecedor (Razão Social)</th>
                            <th>Cidade / UF</th>
                            <th>Telefone</th>
                            <th style="width: 140px; text-align: center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($fornecedores) > 0): ?>
                            <?php foreach ($fornecedores as $f): ?>
                            <tr>
                                <td style="font-family: monospace; font-size: 0.95rem;"><?php echo htmlspecialchars($f['cpf_cnpj']); ?></td>
                                <td><strong><?php echo htmlspecialchars($f['nome_razao_social']); ?></strong></td>
                                <td><?php echo htmlspecialchars($f['cidade'] . '/' . $f['estado']); ?></td>
                                <td><?php echo htmlspecialchars($f['telefone'] ?: '-'); ?></td>
                                <td style="text-align: center;">
                                    <button type="button" class="btn-edit" onclick='editarFornecedor(<?php echo json_encode($f, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Editar</button>
                                    <form action="fornecedores.php" method="POST" style="display:inline;" onsubmit="return confirm('ATENÇÃO: Deseja excluir este fornecedor?');">
                                        <input type="hidden" name="acao" value="excluir">
                                        <input type="hidden" name="id_excluir" value="<?php echo $f['id']; ?>">
                                        <button type="submit" class="btn-danger">Excluir</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align: center; color: var(--text-muted); padding: 30px;">Nenhum fornecedor cadastrado no sistema.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const panel = document.getElementById('formPanel');
        const form = document.getElementById('formFornecedor');

        // ==========================================
        // HIGIENIZAÇÃO DE CAIXA
        // ==========================================
        function forcarMaiuscula(input) {
            if (document.activeElement === input && typeof input.selectionStart === 'number') {
                let start = input.selectionStart;
                let end = input.selectionEnd;
                input.value = input.value.toUpperCase();
                input.setSelectionRange(start, end);
            } else {
                input.value = input.value.toUpperCase();
            }
        }

        function forcarMinuscula(input) {
            if (document.activeElement === input && typeof input.selectionStart === 'number') {
                let start = input.selectionStart;
                let end = input.selectionEnd;
                input.value = input.value.toLowerCase();
                input.setSelectionRange(start, end);
            } else {
                input.value = input.value.toLowerCase();
            }
        }

        // ==========================================
        // MÁSCARAS DE ENTRADA E EVENTOS NATIVOS
        // ==========================================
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

        function mascaraCEP(i) {
            let v = i.value.replace(/\D/g,"");
            v = v.replace(/^(\d{5})(\d)/,"$1-$2");
            i.value = v;
        }

        function dispararMascara(el_id, func_mascara) {
            let el = document.getElementById(el_id);
            if(el && el.value) {
                func_mascara(el);
            }
        }

        // ==========================================
        // APIS DE PREENCHIMENTO (ViaCEP e BrasilAPI)
        // ==========================================
        function buscarCEP(cep) {
            cep = cep.replace(/\D/g, '');
            if (cep.length === 8) {
                document.getElementById('cepStatus').style.display = 'block';
                fetch(`https://viacep.com.br/ws/${cep}/json/`)
                    .then(res => res.json())
                    .then(dados => {
                        document.getElementById('cepStatus').style.display = 'none';
                        if (!("erro" in dados)) {
                            let r = document.getElementById('rua'); r.value = dados.logradouro; forcarMaiuscula(r);
                            let b = document.getElementById('bairro'); b.value = dados.bairro; forcarMaiuscula(b);
                            let c = document.getElementById('cidade'); c.value = dados.localidade; forcarMaiuscula(c);
                            let e = document.getElementById('estado'); e.value = dados.uf; forcarMaiuscula(e);
                            document.getElementById('numero').focus();
                        }
                    })
                    .catch(() => document.getElementById('cepStatus').style.display = 'none');
            }
        }

        function buscarDadosCNPJ(cnpj) {
            cnpj = cnpj.replace(/\D/g, '');
            if (cnpj.length === 14) {
                document.getElementById('cnpjStatus').style.display = 'block';
                fetch(`https://brasilapi.com.br/api/cnpj/v1/${cnpj}`)
                    .then(res => res.json())
                    .then(dados => {
                        document.getElementById('cnpjStatus').style.display = 'none';
                        if (dados.razao_social) {
                            let razao = document.getElementById('nome_razao_social');
                            razao.value = dados.razao_social;
                            forcarMaiuscula(razao);

                            if(dados.email) {
                                let em = document.getElementById('email');
                                em.value = dados.email;
                                forcarMinuscula(em);
                            }
                            
                            if(dados.cep) {
                                document.getElementById('cep').value = dados.cep;
                                dispararMascara('cep', mascaraCEP);
                                buscarCEP(dados.cep);
                            }
                            
                            if(dados.ddd_telefone_1) {
                                document.getElementById('telefone').value = dados.ddd_telefone_1;
                                dispararMascara('telefone', mascaraTelefone);
                            }
                        }
                    })
                    .catch(() => document.getElementById('cnpjStatus').style.display = 'none');
            }
        }

        // ==========================================
        // CONTROLE DO FORMULÁRIO (CRUD)
        // ==========================================
        function novoFornecedor() { 
            form.reset(); 
            document.getElementById('fornecedor_id').value = ''; 
            panel.style.display = 'block'; 
            document.getElementById('cpf_cnpj').focus();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function editarFornecedor(f) {
            document.getElementById('fornecedor_id').value = f.id;
            
            const campos = ['cpf_cnpj', 'nome_razao_social', 'rg_inscricao_estadual', 'email', 'telefone', 'cep', 'rua', 'numero', 'bairro', 'cidade', 'estado'];
            campos.forEach(c => { 
                let el = document.getElementById(c);
                if(el) el.value = f[c] !== null ? f[c] : ''; 
            });
            
            dispararMascara('cpf_cnpj', mascaraCpfCnpj);
            dispararMascara('cep', mascaraCEP);
            dispararMascara('telefone', mascaraTelefone);

            panel.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function fecharForm() { 
            panel.style.display = 'none'; 
        }
    </script>
</body>
</html>