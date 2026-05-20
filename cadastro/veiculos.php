<?php
// Arquivo: /cadastro/veiculos.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing Avançado)
// ==============================================================================
// 1. Tenta criar a tabela do zero se for uma instalação nova
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS veiculos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        placa VARCHAR(10) NOT NULL,
        uf VARCHAR(2) NOT NULL,
        renavam VARCHAR(20) NOT NULL,
        rntrc VARCHAR(20) NOT NULL,
        tara_kg INT NOT NULL DEFAULT 0,
        capacidade_kg INT NOT NULL DEFAULT 0,
        capacidade_m3 DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        tipo_veiculo VARCHAR(50) NOT NULL,
        tipo_carroceria VARCHAR(50) NOT NULL,
        proprietario_cpf_cnpj VARCHAR(20) DEFAULT NULL,
        proprietario_nome VARCHAR(150) DEFAULT NULL,
        status VARCHAR(20) DEFAULT 'ativo',
        UNIQUE KEY unq_placa_emp (placa, empresa_id),
        UNIQUE KEY unq_renavam_emp (renavam, empresa_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) {
    // Ignora
}

// 2. Força a injeção da coluna status em bases legadas que já têm a tabela
try {
    $conn->exec("ALTER TABLE veiculos ADD COLUMN status VARCHAR(20) DEFAULT 'ativo'");
} catch (PDOException $e) {
    // Ignora silenciosamente (Erro 42S21: Duplicate column name)
}

// ==========================================
// FUNÇÕES DE VALIDAÇÃO BACKEND
// ==========================================
function is_cpf($cpf) {
    $cpf = preg_replace('/[^0-9]/', '', $cpf);
    if (strlen($cpf) != 11 || preg_match('/(\d)\1{10}/', $cpf)) return false;
    for ($t = 9; $t < 11; $t++) {
        for ($d = 0, $c = 0; $c < $t; $c++) $d += $cpf[$c] * (($t + 1) - $c);
        $d = ((10 * $d) % 11) % 10;
        if ($cpf[$c] != $d) return false;
    }
    return true;
}

function is_cnpj($cnpj) {
    $cnpj = preg_replace('/[^0-9]/', '', $cnpj);
    if (strlen($cnpj) != 14 || preg_match('/(\d)\1{13}/', $cnpj)) return false;
    for ($i = 0, $j = 5, $soma = 0; $i < 12; $i++) {
        $soma += $cnpj[$i] * $j;
        $j = ($j == 2) ? 9 : $j - 1;
    }
    $resto = $soma % 11;
    if ($cnpj[12] != ($resto < 2 ? 0 : 11 - $resto)) return false;
    for ($i = 0, $j = 6, $soma = 0; $i < 13; $i++) {
        $soma += $cnpj[$i] * $j;
        $j = ($j == 2) ? 9 : $j - 1;
    }
    $resto = $soma % 11;
    return $cnpj[13] == ($resto < 2 ? 0 : 11 - $resto);
}

function validar_placa($placa) {
    return preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $placa);
}

// ==========================================
// PROCESSAMENTO DO CRUD (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        
        $placa = mb_strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $_POST['placa'] ?? ''), 'UTF-8');
        $prop_cpf_cnpj = preg_replace('/[^0-9]/', '', $_POST['proprietario_cpf_cnpj'] ?? '');

        if (!validar_placa($placa)) {
            $msg_feedback = "<div class='alert-error'>Placa inválida. Utilize o formato ABC1234 ou ABC1D23.</div>";
        } elseif (!empty($prop_cpf_cnpj) && strlen($prop_cpf_cnpj) <= 11 && !is_cpf($prop_cpf_cnpj)) {
            $msg_feedback = "<div class='alert-error'>CPF do proprietário inválido.</div>";
        } elseif (!empty($prop_cpf_cnpj) && strlen($prop_cpf_cnpj) > 11 && !is_cnpj($prop_cpf_cnpj)) {
            $msg_feedback = "<div class='alert-error'>CNPJ do proprietário inválido.</div>";
        } else {
            // Sanitização com Strict Types PHP 8+
            $uf = mb_strtoupper(trim($_POST['uf'] ?? ''), 'UTF-8');
            $renavam = preg_replace('/[^0-9]/', '', $_POST['renavam'] ?? '');
            $rntrc = mb_strtoupper(trim($_POST['rntrc'] ?? ''), 'UTF-8');
            $tara_kg = (int)($_POST['tara_kg'] ?? 0);
            $capacidade_kg = (int)($_POST['capacidade_kg'] ?? 0);
            $capacidade_m3 = (float)str_replace(',', '.', $_POST['capacidade_m3'] ?? '0');
            $tipo_veiculo = mb_strtoupper(trim($_POST['tipo_veiculo'] ?? ''), 'UTF-8');
            $tipo_carroceria = mb_strtoupper(trim($_POST['tipo_carroceria'] ?? ''), 'UTF-8');
            $prop_nome = mb_strtoupper(trim($_POST['proprietario_nome'] ?? ''), 'UTF-8');

            $prop_cpf_cnpj = !empty($prop_cpf_cnpj) ? $prop_cpf_cnpj : null;
            $prop_nome = !empty($prop_nome) ? $prop_nome : null;

            try {
                if ($id) {
                    // UPDATE
                    $sql = "UPDATE veiculos SET placa=?, uf=?, renavam=?, rntrc=?, tara_kg=?, capacidade_kg=?, capacidade_m3=?, tipo_veiculo=?, tipo_carroceria=?, proprietario_cpf_cnpj=?, proprietario_nome=? WHERE id=? AND empresa_id=?";
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$placa, $uf, $renavam, $rntrc, $tara_kg, $capacidade_kg, $capacidade_m3, $tipo_veiculo, $tipo_carroceria, $prop_cpf_cnpj, $prop_nome, $id, $sessao_empresa_id]);
                    $msg_feedback = "<div class='alert-success'>Veículo atualizado com sucesso.</div>";
                } else {
                    // INSERT
                    $sql = "INSERT INTO veiculos (empresa_id, placa, uf, renavam, rntrc, tara_kg, capacidade_kg, capacidade_m3, tipo_veiculo, tipo_carroceria, proprietario_cpf_cnpj, proprietario_nome, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ativo')";
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$sessao_empresa_id, $placa, $uf, $renavam, $rntrc, $tara_kg, $capacidade_kg, $capacidade_m3, $tipo_veiculo, $tipo_carroceria, $prop_cpf_cnpj, $prop_nome]);
                    $msg_feedback = "<div class='alert-success'>Veículo cadastrado com sucesso.</div>";
                }
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $msg_feedback = "<div class='alert-error'>Erro: Placa ou Renavam já cadastrados no sistema.</div>";
                } else {
                    $msg_feedback = "<div class='alert-error'>Erro Crítico SQL: " . htmlspecialchars($e->getMessage()) . "</div>";
                }
            }
        }
    } elseif ($acao === 'excluir') {
        $id_excluir = (int)$_POST['id_excluir'];
        try {
            $stmt = $conn->prepare("UPDATE veiculos SET status = 'inativo' WHERE id=? AND empresa_id=?");
            $stmt->execute([$id_excluir, $sessao_empresa_id]);
            $msg_feedback = "<div class='alert-success'>Veículo inativado com sucesso.</div>";
        } catch (PDOException $e) {
            $msg_feedback = "<div class='alert-error'>Erro ao inativar veículo: " . htmlspecialchars($e->getMessage()) . "</div>";
        }
    }
}

// Leitura da base de veículos (Exibe o log do SQL se falhar)
$veiculos = [];
try {
    $stmt_lista = $conn->prepare("SELECT * FROM veiculos WHERE empresa_id = ? AND (status = 'ativo' OR status IS NULL) ORDER BY placa ASC");
    $stmt_lista->execute([$sessao_empresa_id]);
    $veiculos = $stmt_lista->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $msg_feedback = "<div class='alert-error'>Falha de Banco de Dados: " . htmlspecialchars($e->getMessage()) . "</div>";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cadastro de Veículos | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/logo.png" type="image/png">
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
        
        .btn-danger { background: var(--cpxb-pink); color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; font-weight: bold; }
        .btn-edit { background: #2e7d32; color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; margin-right: 5px; font-weight: bold; }
        
        /* TABELA COM SCROLL VERTICAL LIMITADO (400PX) */
        .table-responsive { 
            width: 100%; 
            max-height: 400px;
            overflow-y: auto; 
            overflow-x: auto; 
            -webkit-overflow-scrolling: touch; 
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
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }
        .action-buttons { grid-column: 1 / -1; display: flex; gap: 10px; margin-top: 15px; border-top: 1px solid #eee; padding-top: 15px; }

        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }

        /* Media Queries - Responsividade Absoluta */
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
                <h2>Gestão de Veículos (Frota / Transporte)</h2>
                <button class="btn-action btn-action-auto" onclick="novoVeiculo()">+ Novo Veículo</button>
            </div>

            <div class="form-panel" id="formPanel">
                <form action="veiculos.php" method="POST" id="formVeiculo">
                    <input type="hidden" name="acao" value="salvar">
                    <input type="hidden" name="id" id="veiculo_id" value="">

                    <div class="form-grid">
                        <div class="section-title">Identificação do Veículo</div>
                        <div class="form-group">
                            <label>Placa *</label>
                            <input type="text" name="placa" id="placa" class="form-control uppercase" required maxlength="7" placeholder="ABC1D23" oninput="mascaraPlaca(this)">
                        </div>
                        <div class="form-group">
                            <label>UF *</label>
                            <input type="text" name="uf" id="uf" class="form-control uppercase" required maxlength="2" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group span-2">
                            <label>Renavam *</label>
                            <input type="text" name="renavam" id="renavam" class="form-control" required maxlength="11" oninput="this.value = this.value.replace(/[^0-9]/g, '')">
                        </div>
                        <div class="form-group span-2">
                            <label>Tipo de Veículo (Sefaz) *</label>
                            <select name="tipo_veiculo" id="tipo_veiculo" class="form-control" required>
                                <option value="TRACAO">Tração</option>
                                <option value="REBOQUE">Reboque</option>
                            </select>
                        </div>
                        <div class="form-group span-2">
                            <label>Tipo de Carroceria *</label>
                            <select name="tipo_carroceria" id="tipo_carroceria" class="form-control" required>
                                <option value="NAO_APLICAVEL">00 - Não Aplicável</option>
                                <option value="ABERTA">01 - Aberta</option>
                                <option value="FECHADA_BAU">02 - Fechada/Baú</option>
                                <option value="GRANELEIRA">03 - Graneleira</option>
                                <option value="PORTA_CONTAINER">04 - Porta Container</option>
                                <option value="SIDER">05 - Sider</option>
                            </select>
                        </div>

                        <div class="section-title">Dados de Capacidade e RNTRC</div>
                        <div class="form-group span-2">
                            <label>RNTRC (ANTT) *</label>
                            <input type="text" name="rntrc" id="rntrc" class="form-control uppercase" required maxlength="20" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group">
                            <label>Tara (KG) *</label>
                            <input type="number" name="tara_kg" id="tara_kg" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Capacidade Carga (KG) *</label>
                            <input type="number" name="capacidade_kg" id="capacidade_kg" class="form-control" required>
                        </div>
                        <div class="form-group span-2">
                            <label>Capacidade (M3)</label>
                            <input type="number" step="0.01" name="capacidade_m3" id="capacidade_m3" class="form-control">
                        </div>

                        <div class="section-title">Proprietário (Terceiros / Agregados)</div>
                        <div class="form-group span-2">
                            <label>CPF ou CNPJ do Proprietário</label>
                            <input type="text" name="proprietario_cpf_cnpj" id="proprietario_cpf_cnpj" class="form-control" placeholder="Apenas números" oninput="mascaraCpfCnpj(this)">
                            <small id="status_api" style="color: var(--cpxb-pink); font-size: 0.8rem; display: none; margin-top: 5px;">Buscando dados na Receita...</small>
                        </div>
                        <div class="form-group span-2">
                            <label>Nome / Razão Social do Proprietário</label>
                            <input type="text" name="proprietario_nome" id="proprietario_nome" class="form-control uppercase" maxlength="150" oninput="forcarMaiuscula(this)">
                        </div>

                        <div class="action-buttons">
                            <button type="submit" class="btn-action">Salvar Veículo</button>
                            <button type="button" class="btn-action" style="background: #999;" onclick="fecharForm()">Cancelar</button>
                        </div>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Placa</th>
                            <th>UF</th>
                            <th>Renavam</th>
                            <th>Tipo</th>
                            <th>Capacidade (KG)</th>
                            <th style="width: 140px; text-align: center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($veiculos) > 0): ?>
                            <?php foreach ($veiculos as $v): ?>
                                <tr>
                                    <td style="font-family: monospace; font-size: 1.05rem;"><strong><?php echo htmlspecialchars($v['placa']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($v['uf']); ?></td>
                                    <td><?php echo htmlspecialchars($v['renavam']); ?></td>
                                    <td><?php echo htmlspecialchars($v['tipo_veiculo']); ?></td>
                                    <td><?php echo number_format($v['capacidade_kg'], 0, '', '.'); ?></td>
                                    <td style="text-align: center;">
                                        <button type="button" class="btn-edit" onclick='editarVeiculo(<?php echo json_encode($v, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Editar</button>
                                        <form action="veiculos.php" method="POST" style="display:inline;" onsubmit="return confirm('Deseja inativar este veículo?');">
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id_excluir" value="<?php echo $v['id']; ?>">
                                            <button type="submit" class="btn-danger">Inativar</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="6" style="text-align: center; color: var(--text-muted); padding: 30px;">Nenhum veículo cadastrado no sistema.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const panel = document.getElementById('formPanel');
        const form = document.getElementById('formVeiculo');

        // ==========================================
        // FORÇAR CAIXA ALTA E MÁSCARAS
        // ==========================================
        function forcarMaiuscula(input) {
            let start = input.selectionStart;
            let end = input.selectionEnd;
            input.value = input.value.toUpperCase();
            input.setSelectionRange(start, end);
        }

        function mascaraPlaca(i) {
            let v = i.value.toUpperCase().replace(/[^A-Z0-9]/g, "");
            i.value = v;
        }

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

            let cnpj_limpo = i.value.replace(/\D/g, "");
            if (cnpj_limpo.length === 14) {
                buscarCNPJ(cnpj_limpo);
            }
        }

        async function buscarCNPJ(cnpj) {
            const statusLabel = document.getElementById('status_api');
            const razaoInput = document.getElementById('proprietario_nome');
            
            statusLabel.style.display = 'block';
            statusLabel.style.color = 'var(--cpxb-blue)';
            statusLabel.innerText = "Buscando dados na Receita Federal...";

            try {
                const response = await fetch(`https://brasilapi.com.br/api/cnpj/v1/${cnpj}`);
                if (response.ok) {
                    const data = await response.json();
                    razaoInput.value = (data.razao_social || '').toUpperCase();
                    statusLabel.style.color = '#2e7d32';
                    statusLabel.innerText = "Dados carregados com sucesso!";
                    setTimeout(() => { statusLabel.style.display = 'none'; }, 3000);
                } else {
                    throw new Error("CNPJ não localizado.");
                }
            } catch (error) {
                statusLabel.style.color = 'var(--cpxb-pink)';
                statusLabel.innerText = "CNPJ inválido ou API indisponível.";
            }
        }

        // ==========================================
        // CONTROLE DO FORMULÁRIO
        // ==========================================
        function novoVeiculo() {
            form.reset();
            document.getElementById('veiculo_id').value = '';
            document.getElementById('status_api').style.display = 'none';
            panel.style.display = 'block';
            document.getElementById('placa').focus();
        }

        function editarVeiculo(v) {
            document.getElementById('veiculo_id').value = v.id;
            const campos = ['placa', 'uf', 'renavam', 'tipo_veiculo', 'tipo_carroceria', 'rntrc', 'tara_kg', 'capacidade_kg', 'capacidade_m3', 'proprietario_cpf_cnpj', 'proprietario_nome'];
            
            campos.forEach(campo => {
                let el = document.getElementById(campo);
                if (el) {
                    el.value = v[campo] !== null ? v[campo] : '';
                    if (campo === 'proprietario_cpf_cnpj') {
                        let val = el.value.replace(/\D/g, "");
                        if(val.length > 0) {
                            el.value = val;
                            let event = new Event('input', { bubbles: true });
                            let old_val = el.value;
                            el.value = old_val;
                            mascaraCpfCnpj(el);
                        }
                    }
                }
            });
            
            document.getElementById('status_api').style.display = 'none';
            panel.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function fecharForm() {
            panel.style.display = 'none';
        }
    </script>
</body>
</html>