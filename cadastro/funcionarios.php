<?php
// Arquivo: /cadastro/funcionarios.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing Avançado)
// ==============================================================================
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS usuarios (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        nome VARCHAR(150) NOT NULL,
        email VARCHAR(100) NOT NULL,
        senha_hash VARCHAR(255) NOT NULL,
        nivel_permissao VARCHAR(50) DEFAULT 'atendente',
        status VARCHAR(20) DEFAULT 'ativo',
        token_ponto VARCHAR(10) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unq_email_usr (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) { }

// Colunas de RH
$colunas_rh = [
    "cpf" => "VARCHAR(20) DEFAULT NULL",
    "rg" => "VARCHAR(30) DEFAULT NULL",
    "ctps" => "VARCHAR(50) DEFAULT NULL",
    "cargo" => "VARCHAR(100) DEFAULT NULL",
    "salario" => "DECIMAL(15,2) DEFAULT 0.00",
    "data_admissao" => "DATE DEFAULT NULL"
];
foreach ($colunas_rh as $coluna => $tipo) {
    try { $conn->exec("ALTER TABLE usuarios ADD COLUMN {$coluna} {$tipo}"); } catch (PDOException $e) { }
}

// Colunas da Matriz de Jornada (7 dias x 4 horários)
$dias_semana = ['seg', 'ter', 'qua', 'qui', 'sex', 'sab', 'dom'];
foreach ($dias_semana as $d) {
    try { $conn->exec("ALTER TABLE usuarios ADD COLUMN {$d}_entrada TIME DEFAULT NULL"); } catch (PDOException $e) {}
    try { $conn->exec("ALTER TABLE usuarios ADD COLUMN {$d}_int_out TIME DEFAULT NULL"); } catch (PDOException $e) {}
    try { $conn->exec("ALTER TABLE usuarios ADD COLUMN {$d}_int_in TIME DEFAULT NULL"); } catch (PDOException $e) {}
    try { $conn->exec("ALTER TABLE usuarios ADD COLUMN {$d}_saida TIME DEFAULT NULL"); } catch (PDOException $e) {}
}

// 1. RBAC (Role-Based Access Control)
$is_admin = isset($sessao_user_nivel) && in_array(strtolower($sessao_user_nivel), ['admin', 'gerente']);
if (!$is_admin) {
    header("Location: ../admin/index.php?erro=acesso_negado");
    exit();
}

// ==========================================
// FUNÇÃO GERADORA DE TOKEN
// ==========================================
function gerarTokenAlfadecimal() {
    $caracteres = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $token = '';
    for ($i = 0; $i < 4; $i++) {
        $token .= $caracteres[random_int(0, strlen($caracteres) - 1)];
    }
    return $token;
}

// ==========================================
// PROCESSAMENTO DE DADOS (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'salvar') {
    
    $id            = !empty($_POST['id']) ? (int)$_POST['id'] : null;
    $nome          = mb_strtoupper(trim($_POST['nome'] ?? ''), 'UTF-8');
    $email         = filter_var(strtolower(trim($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL);
    $nivel         = $_POST['nivel_permissao'] ?? 'atendente';
    $status        = $_POST['status'] ?? 'ativo';
    $senha         = $_POST['senha'] ?? '';
    $senha_conf    = $_POST['senha_confirmacao'] ?? '';

    // Dados de RH
    $cpf           = preg_replace('/[^0-9]/', '', $_POST['cpf'] ?? '');
    $rg            = mb_strtoupper(trim($_POST['rg'] ?? ''), 'UTF-8');
    $ctps          = mb_strtoupper(trim($_POST['ctps'] ?? ''), 'UTF-8');
    $cargo         = mb_strtoupper(trim($_POST['cargo'] ?? ''), 'UTF-8');
    $salario       = (float)str_replace(['.', ','], ['', '.'], $_POST['salario'] ?? '0');
    $data_admissao = !empty($_POST['data_admissao']) ? $_POST['data_admissao'] : null;

    // Processamento Dinâmico da Matriz de Jornada
    $jornada_campos = [];
    $jornada_valores = [];
    foreach ($dias_semana as $d) {
        $jornada_campos[] = "{$d}_entrada=?";
        $jornada_campos[] = "{$d}_int_out=?";
        $jornada_campos[] = "{$d}_int_in=?";
        $jornada_campos[] = "{$d}_saida=?";

        $jornada_valores[] = !empty($_POST["{$d}_entrada"]) ? $_POST["{$d}_entrada"] : null;
        $jornada_valores[] = !empty($_POST["{$d}_int_out"]) ? $_POST["{$d}_int_out"] : null;
        $jornada_valores[] = !empty($_POST["{$d}_int_in"]) ? $_POST["{$d}_int_in"] : null;
        $jornada_valores[] = !empty($_POST["{$d}_saida"]) ? $_POST["{$d}_saida"] : null;
    }

    if (!$email) {
        $msg_feedback = "<div class='alert-error'>O e-mail informado é inválido.</div>";
    } elseif ($id === (int)($sessao_user_id ?? 0) && ($status !== 'ativo' || $nivel !== ($sessao_user_nivel ?? ''))) {
        $msg_feedback = "<div class='alert-error'>SEGURANÇA: Você não pode alterar seu próprio status ou nível de acesso.</div>";
    } elseif (!empty($senha) && $senha !== $senha_conf) {
        $msg_feedback = "<div class='alert-error'>Divergência na confirmação de senha.</div>";
    } else {
        try {
            $conn->beginTransaction();

            $str_jornada_upd = implode(', ', $jornada_campos);

            if ($id) {
                // UPDATE Mapeado
                $sql = "UPDATE usuarios SET 
                        nome=?, email=?, nivel_permissao=?, status=?, 
                        cpf=?, rg=?, ctps=?, cargo=?, salario=?, data_admissao=?,
                        {$str_jornada_upd}
                        WHERE id=? AND empresa_id=?";
                
                $params = array_merge(
                    [$nome, $email, $nivel, $status, $cpf, $rg, $ctps, $cargo, $salario, $data_admissao],
                    $jornada_valores,
                    [$id, $sessao_empresa_id]
                );
                
                $stmt = $conn->prepare($sql);
                $stmt->execute($params);
                
                if (!empty($senha)) {
                    $hash = password_hash($senha, PASSWORD_BCRYPT);
                    $conn->prepare("UPDATE usuarios SET senha_hash=? WHERE id=? AND empresa_id=?")->execute([$hash, $id, $sessao_empresa_id]);
                }
                $msg_feedback = "<div class='alert-success'>Colaborador atualizado com sucesso.</div>";
            } else {
                // INSERT Mapeado com Gerador de Token Alfadecimal Anti-Colisão
                $token_gerado = false;
                $token = '';
                while (!$token_gerado) {
                    $token = gerarTokenAlfadecimal();
                    $check = $conn->prepare("SELECT id FROM usuarios WHERE token_ponto = ?");
                    $check->execute([$token]);
                    if (!$check->fetch()) $token_gerado = true;
                }

                $hash = password_hash($senha, PASSWORD_BCRYPT);
                
                $campos_insert = "empresa_id, token_ponto, nome, email, senha_hash, nivel_permissao, status, cpf, rg, ctps, cargo, salario, data_admissao";
                $placeholders = "?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?";
                
                foreach ($dias_semana as $d) {
                    $campos_insert .= ", {$d}_entrada, {$d}_int_out, {$d}_int_in, {$d}_saida";
                    $placeholders .= ", ?, ?, ?, ?";
                }

                $sql = "INSERT INTO usuarios ({$campos_insert}) VALUES ({$placeholders})";
                
                $params = array_merge(
                    [$sessao_empresa_id, $token, $nome, $email, $hash, $nivel, $status, $cpf, $rg, $ctps, $cargo, $salario, $data_admissao],
                    $jornada_valores
                );

                $conn->prepare($sql)->execute($params);
                $msg_feedback = "<div class='alert-success'>Funcionário cadastrado. Token de Ponto: <strong>$token</strong></div>";
            }

            $conn->commit();
        } catch (PDOException $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            if ($e->getCode() == 23000) {
                $msg_feedback = "<div class='alert-error'>Este e-mail ou CPF já está vinculado a outra conta.</div>";
            } else {
                error_log("Erro RH: " . $e->getMessage());
                $msg_feedback = "<div class='alert-error'>Falha interna ao salvar dados.</div>";
            }
        }
    }
}

// Listagem
$funcionarios = [];
try {
    $stmt = $conn->prepare("SELECT * FROM usuarios WHERE empresa_id = ? ORDER BY status ASC, nome ASC");
    $stmt->execute([$sessao_empresa_id]);
    $funcionarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $msg_feedback = "<div class='alert-error'>Falha ao carregar lista de colaboradores.</div>";
}

$labels_dias = [
    'seg' => 'Segunda-feira', 'ter' => 'Terça-feira', 'qua' => 'Quarta-feira',
    'qui' => 'Quinta-feira', 'sex' => 'Sexta-feira', 'sab' => 'Sábado', 'dom' => 'Domingo'
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão de Colaboradores | CPXB ERP</title>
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
        .btn-edit { background: #2e7d32; color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; font-weight: bold; text-transform: uppercase; }

        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 30px; display: none; border-top: 5px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; position: relative; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }
        .action-buttons { grid-column: 1 / -1; display: flex; gap: 10px; margin-top: 15px; border-top: 1px solid #eee; padding-top: 15px; }

        /* Matriz de Jornada */
        .matrix-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .matrix-table th, .matrix-table td { padding: 8px; border: 1px solid #ddd; text-align: center; }
        .matrix-table th { background: #f0f4f8; color: #555; font-size: 0.85rem; }
        .matrix-table td { background: #fff; }
        .matrix-table input[type="time"] { width: 100%; padding: 6px; border: 1px solid #ccc; border-radius: 4px; text-align: center; }
        .matrix-table td.day-label { font-weight: bold; background: #f9f9f9; text-align: left; }

        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        .data-table th { background: var(--cpxb-black); color: var(--cpxb-white); font-size: 0.9rem; text-transform: uppercase; }

        .token-badge { background: #333; color: #fff; padding: 4px 10px; border-radius: 4px; font-family: monospace; font-weight: bold; font-size: 1.1rem; letter-spacing: 2px; }
        .status-badge { padding: 4px 8px; border-radius: 4px; font-size: 0.75rem; font-weight: 800; text-transform: uppercase; }
        .bg-ativo { background: var(--success-color); color: #fff; }
        .bg-inativo { background: var(--danger-color); color: #fff; }

        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }

        @media (max-width: 1024px) { .form-grid { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 768px) {
            .page-header { flex-direction: column; align-items: stretch; }
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .action-buttons { flex-direction: column; }
            .btn-action-auto { width: 100%; }
            .matrix-table th, .matrix-table td { padding: 4px; font-size: 0.8rem; }
            .matrix-table input[type="time"] { padding: 4px 2px; font-size: 0.8rem; }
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
                    <h2>Equipe e Recursos Humanos</h2>
                    <p style="color: var(--text-muted); margin-top:5px;">Cadastro completo, jornadas diárias e acessos.</p>
                </div>
                <button class="btn-action btn-action-auto" onclick="abrirForm()">+ CADASTRAR FUNCIONÁRIO</button>
            </div>

            <?php echo $msg_feedback; ?>

            <div class="form-panel" id="formPanel">
                <form action="funcionarios.php" method="POST" id="formFunc">
                    <input type="hidden" name="acao" value="salvar">
                    <input type="hidden" name="id" id="func_id">

                    <div class="form-grid">
                        <div class="section-title" style="margin-top:0;">1. Identificação Básica</div>
                        <div class="form-group span-2">
                            <label>Nome Completo *</label>
                            <input type="text" name="nome" id="nome" class="form-control uppercase" required maxlength="150" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group span-2">
                            <label>E-mail de Contato / Login *</label>
                            <input type="email" name="email" id="email" class="form-control lowercase" required maxlength="100" oninput="forcarMinuscula(this)">
                        </div>

                        <div class="section-title">2. Documentação e Dados de RH</div>
                        <div class="form-group">
                            <label>CPF</label>
                            <input type="text" name="cpf" id="cpf" class="form-control" maxlength="14" oninput="mascaraCPF(this)">
                        </div>
                        <div class="form-group">
                            <label>RG</label>
                            <input type="text" name="rg" id="rg" class="form-control uppercase" maxlength="30" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group">
                            <label>CTPS (Carteira de Trabalho)</label>
                            <input type="text" name="ctps" id="ctps" class="form-control uppercase" maxlength="50" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group">
                            <label>Data de Admissão</label>
                            <input type="date" name="data_admissao" id="data_admissao" class="form-control">
                        </div>
                        <div class="form-group span-2">
                            <label>Cargo / Função</label>
                            <input type="text" name="cargo" id="cargo" class="form-control uppercase" maxlength="100" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group span-2">
                            <label>Salário Base (R$)</label>
                            <input type="text" name="salario" id="salario" class="form-control money" placeholder="0,00">
                        </div>

                        <div class="section-title">3. Matriz de Jornada Semanal (Deixe em branco se não houver expediente)</div>
                        <div class="form-group span-4">
                            <div class="table-responsive" style="box-shadow: none; border: 1px solid #eee;">
                                <table class="matrix-table">
                                    <thead>
                                        <tr>
                                            <th style="width: 20%;">Dia da Semana</th>
                                            <th style="width: 20%;">Entrada</th>
                                            <th style="width: 20%;">Saída P/ Almoço</th>
                                            <th style="width: 20%;">Retorno Almoço</th>
                                            <th style="width: 20%;">Saída Final</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($dias_semana as $key => $d): ?>
                                        <tr>
                                            <td class="day-label"><?php echo $labels_dias[$d]; ?></td>
                                            <td><input type="time" name="<?php echo $d; ?>_entrada" id="<?php echo $d; ?>_entrada"></td>
                                            <td><input type="time" name="<?php echo $d; ?>_int_out" id="<?php echo $d; ?>_int_out"></td>
                                            <td><input type="time" name="<?php echo $d; ?>_int_in" id="<?php echo $d; ?>_int_in"></td>
                                            <td><input type="time" name="<?php echo $d; ?>_saida" id="<?php echo $d; ?>_saida"></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="section-title">4. Credenciais e Permissões do Sistema</div>
                        <div class="form-group span-2">
                            <label>Nível de Acesso *</label>
                            <select name="nivel_permissao" id="nivel" class="form-control" required>
                                <option value="atendente">Atendente (Vendas/Consultas)</option>
                                <option value="caixa">Operador de Caixa (PDV Completo)</option>
                                <option value="gerente">Gerente (Relatórios e Estoque)</option>
                                <option value="admin">Administrador (Acesso Total)</option>
                            </select>
                        </div>
                        <div class="form-group span-2">
                            <label>Status do Usuário *</label>
                            <select name="status" id="status" class="form-control" required>
                                <option value="ativo">Ativo - Acesso Liberado</option>
                                <option value="inativo">Inativo - Acesso Bloqueado/Desligado</option>
                            </select>
                        </div>
                        <div class="form-group span-2">
                            <label>Nova Senha (deixe em branco para não alterar)</label>
                            <input type="password" name="senha" id="senha" class="form-control" placeholder="Mínimo 6 caracteres" oninput="validarSenhas()">
                        </div>
                        <div class="form-group span-2">
                            <label>Confirmar Senha</label>
                            <input type="password" name="senha_confirmacao" id="senha_conf" class="form-control" oninput="validarSenhas()">
                        </div>

                        <div class="action-buttons">
                            <button type="submit" class="btn-action btn-action-auto" id="btnSalvar">GRAVAR DADOS</button>
                            <button type="button" class="btn-action btn-action-auto" style="background:#666;" onclick="fecharForm()">CANCELAR</button>
                        </div>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Colaborador / Cargo</th>
                            <th>Nível ERP</th>
                            <th style="text-align:center;">Token Ponto</th>
                            <th style="text-align:center;">Status</th>
                            <th style="width:100px; text-align:center;">Ação</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($funcionarios) > 0): ?>
                            <?php foreach ($funcionarios as $f): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($f['nome']); ?></strong><br>
                                    <small style="color:#777; font-weight: bold;"><?php echo htmlspecialchars($f['cargo'] ?: 'CARGO NÃO DEFINIDO'); ?></small> | 
                                    <small style="color:#999;"><?php echo htmlspecialchars($f['email']); ?></small>
                                </td>
                                <td><?php echo strtoupper(htmlspecialchars($f['nivel_permissao'])); ?></td>
                                <td style="text-align:center;"><span class="token-badge"><?php echo htmlspecialchars($f['token_ponto'] ?? '---'); ?></span></td>
                                <td style="text-align:center;">
                                    <span class="status-badge bg-<?php echo htmlspecialchars($f['status']); ?>"><?php echo htmlspecialchars($f['status']); ?></span>
                                </td>
                                <td style="text-align:center;">
                                    <button class="btn-edit" onclick='editar(<?php echo json_encode($f, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>EDITAR</button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align:center; padding:30px; color:#999;">Nenhum colaborador encontrado.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const panel = document.getElementById('formPanel');
        const form = document.getElementById('formFunc');

        function forcarMaiuscula(input) {
            let start = input.selectionStart;
            let end = input.selectionEnd;
            input.value = input.value.toUpperCase();
            input.setSelectionRange(start, end);
        }

        function forcarMinuscula(input) {
            let start = input.selectionStart;
            let end = input.selectionEnd;
            input.value = input.value.toLowerCase();
            input.setSelectionRange(start, end);
        }

        function mascaraCPF(i) {
            let v = i.value.replace(/\D/g,"");
            v = v.replace(/(\d{3})(\d)/,"$1.$2");
            v = v.replace(/(\d{3})(\d)/,"$1.$2");
            v = v.replace(/(\d{3})(\d{1,2})$/,"$1-$2");
            i.value = v;
        }

        document.querySelectorAll('.money').forEach(input => {
            input.addEventListener('input', e => {
                let v = e.target.value.replace(/\D/g, '');
                v = (v / 100).toFixed(2).replace(".", ",");
                v = v.replace(/(\d)(?=(\d{3})+(?!\d))/g, "$1.");
                e.target.value = v;
            });
            input.addEventListener('focus', e => e.target.select());
        });

        function dispararMascara(el_id, func_mascara) {
            let el = document.getElementById(el_id);
            if(el && el.value) { func_mascara(el); }
        }

        function abrirForm() {
            form.reset();
            document.getElementById('func_id').value = '';
            document.getElementById('senha').required = true;
            panel.style.display = 'block';
            document.getElementById('nome').focus();
        }

        function editar(f) {
            document.getElementById('func_id').value = f.id;
            
            // Mapeamento campos de RH/Sistema
            const campos = ['nome', 'email', 'cpf', 'rg', 'ctps', 'cargo', 'data_admissao', 'nivel_permissao', 'status'];
            campos.forEach(c => {
                let el = document.getElementById(c);
                if(el) el.value = f[c] !== null ? f[c] : '';
            });

            // Mapeamento da Matriz de Jornada
            const dias_semana = ['seg', 'ter', 'qua', 'qui', 'sex', 'sab', 'dom'];
            dias_semana.forEach(d => {
                let ent = document.getElementById(d + '_entrada');
                if(ent) ent.value = f[d + '_entrada'] !== null ? f[d + '_entrada'] : '';
                
                let out = document.getElementById(d + '_int_out');
                if(out) out.value = f[d + '_int_out'] !== null ? f[d + '_int_out'] : '';
                
                let inn = document.getElementById(d + '_int_in');
                if(inn) inn.value = f[d + '_int_in'] !== null ? f[d + '_int_in'] : '';
                
                let sai = document.getElementById(d + '_saida');
                if(sai) sai.value = f[d + '_saida'] !== null ? f[d + '_saida'] : '';
            });

            let el_salario = document.getElementById('salario');
            if (f.salario) {
                let val = parseFloat(f.salario).toFixed(2).replace(".", ",");
                val = val.replace(/(\d)(?=(\d{3})+(?!\d))/g, "$1.");
                el_salario.value = val;
            } else {
                el_salario.value = '';
            }

            dispararMascara('cpf', mascaraCPF);
            
            document.getElementById('senha').required = false;
            document.getElementById('senha').value = '';
            document.getElementById('senha_conf').value = '';
            validarSenhas(); 
            
            panel.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function fecharForm() { panel.style.display = 'none'; }

        function validarSenhas() {
            const s1 = document.getElementById('senha').value;
            const s2 = document.getElementById('senha_conf').value;
            const btn = document.getElementById('btnSalvar');
            
            if (s1 !== s2) {
                btn.disabled = true;
                btn.style.opacity = '0.5';
                btn.innerText = 'SENHAS DIVERGENTES';
            } else {
                btn.disabled = false;
                btn.style.opacity = '1';
                btn.innerText = 'GRAVAR DADOS';
            }
        }
    </script>
</body>
</html>