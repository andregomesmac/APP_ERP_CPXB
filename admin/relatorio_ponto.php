<?php
// Arquivo: /admin/relatorio_ponto.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Regra de Negócio: Módulo restrito a assinantes Premium
if ((int)$sessao_plano_id !== 2) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=ponto_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// Tratamento de Filtros e Datas
$filtro_funcionario = $_GET['funcionario_token'] ?? '';
$data_inicio = $_GET['data_inicio'] ?? date('Y-m-01'); 
$data_fim = $_GET['data_fim'] ?? date('Y-m-t');

// Busca funcionários para o filtro (Apenas ativos da empresa logada)
$stmt_funcs = $conn->prepare("SELECT nome, token_ponto FROM usuarios WHERE empresa_id = ? AND status = 'ativo' ORDER BY nome ASC");
$stmt_funcs->execute([$sessao_empresa_id]);
$lista_funcionarios = $stmt_funcs->fetchAll(PDO::FETCH_ASSOC);

$data_inicio_query = $data_inicio . ' 00:00:00';
$data_fim_query = $data_fim . ' 23:59:59';

$sql_relatorio = "
    SELECT pr.*, u.nome as funcionario_nome 
    FROM ponto_registros pr 
    INNER JOIN usuarios u ON pr.funcionario_token = u.token_ponto 
    INNER JOIN empresas e ON pr.empresa_token = e.token_hex
    WHERE e.id = ? 
    AND pr.data_hora >= ? 
    AND pr.data_hora <= ?
";
$params = [$sessao_empresa_id, $data_inicio_query, $data_fim_query];

if (!empty($filtro_funcionario)) {
    $sql_relatorio .= " AND pr.funcionario_token = ?";
    $params[] = $filtro_funcionario;
}

$sql_relatorio .= " ORDER BY pr.data_hora DESC";

$stmt_rel = $conn->prepare($sql_relatorio);
$stmt_rel->execute($params);
$registros_ponto = $stmt_rel->fetchAll(PDO::FETCH_ASSOC);

$tipos_amigaveis = [
    'entrada'      => '<span class="badge badge-in">Entrada</span>',
    'saida'        => '<span class="badge badge-out">Saída</span>',
    'pausa_inicio' => '<span class="badge badge-pause">Início Pausa</span>',
    'pausa_fim'    => '<span class="badge badge-return">Retorno</span>'
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Espelho de Ponto | CPXB ERP</title>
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
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        .form-control { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; background: #fff; outline: none; }
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-transform: uppercase; text-decoration: none; display: flex; align-items: center; justify-content: center; }
        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; }
        .data-table th { background: var(--cpxb-black, #111); color: var(--cpxb-white, #fff); font-size: 0.9rem; text-transform: uppercase; }
        .filter-panel { background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 20px; border-left: 4px solid var(--cpxb-pink, #d81b60); display: flex; gap: 15px; align-items: flex-end; flex-wrap: wrap; }
        .badge { padding: 6px 12px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; color: #fff; text-transform: uppercase; display: inline-block; text-align: center; min-width: 100px; }
        .badge-in { background: #2e7d32; }
        .badge-out { background: #c62828; }
        .badge-pause { background: #f57c00; }
        .badge-return { background: #1976d2; }
        
        .photo-thumb { width: 50px; height: 50px; object-fit: cover; border-radius: 4px; border: 1px solid #ccc; cursor: pointer; transition: 0.2s; }
        .photo-thumb:hover { border-color: var(--cpxb-pink, #d81b60); transform: scale(1.1); }

        /* ==========================================
           MODAL DE FOTO (SÊNIOR)
           ========================================== */
        .modal-ponto { display: none; position: fixed; z-index: 9999; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.9); align-items: center; justify-content: center; padding: 20px; }
        .modal-content { max-width: 90%; max-height: 90%; border-radius: 8px; border: 3px solid #fff; box-shadow: 0 0 30px rgba(0,0,0,0.5); }
        .modal-close { position: absolute; top: 20px; right: 30px; color: #fff; font-size: 40px; font-weight: bold; cursor: pointer; transition: 0.3s; line-height: 1; }
        .modal-close:hover { color: var(--cpxb-pink); }

        .gps-link { color: var(--cpxb-blue, #1565c0); text-decoration: none; font-weight: bold; font-size: 0.85rem; display: inline-flex; align-items: center; gap: 4px; }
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
                <h2>Espelho de Ponto Eletrônico</h2>
                <p>Auditoria completa de jornadas com registro fotográfico e geolocalização.</p>
            </div>

            <form class="filter-panel" method="GET">
                <div class="form-group" style="flex: 2;">
                    <label>Funcionário</label>
                    <select name="funcionario_token" class="form-control">
                        <option value="">Todos os Funcionários</option>
                        <?php foreach ($lista_funcionarios as $lf): ?>
                            <option value="<?php echo htmlspecialchars($lf['token_ponto']); ?>" <?php echo $filtro_funcionario === $lf['token_ponto'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($lf['nome']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Data Início</label>
                    <input type="date" name="data_inicio" class="form-control" value="<?php echo htmlspecialchars($data_inicio); ?>" required>
                </div>
                <div class="form-group">
                    <label>Data Fim</label>
                    <input type="date" name="data_fim" class="form-control" value="<?php echo htmlspecialchars($data_fim); ?>" required>
                </div>
                <div style="display: flex; gap: 10px; flex: 1;">
                    <button type="submit" class="btn-action" style="flex: 1;">Filtrar</button>
                    <a href="<?php echo BASE_URL; ?>/ponto/" target="_blank" class="btn-action" style="background: var(--cpxb-pink, #d81b60); flex: 1;">Abrir Terminal</a>
                </div>
            </form>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width: 70px; text-align: center;">Biometria</th>
                            <th>Data / Hora</th>
                            <th>Colaborador</th>
                            <th style="text-align: center;">Evento</th>
                            <th>Localização (GPS)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($registros_ponto) > 0): ?>
                            <?php foreach ($registros_ponto as $r): ?>
                                <tr>
                                    <td style="text-align: center;">
                                        <?php 
                                        $nome_arquivo_foto = basename($r['foto_path']);
                                        $caminho_fisico = __DIR__ . '/../storage/ponto/' . $nome_arquivo_foto;
                                        $url_foto = rtrim(BASE_URL, '/') . '/storage/ponto/' . $nome_arquivo_foto;

                                        if (!empty($nome_arquivo_foto) && file_exists($caminho_fisico)): 
                                        ?>
                                            <img src="<?php echo htmlspecialchars($url_foto); ?>" 
                                                 class="photo-thumb" 
                                                 alt="Captura Facial" 
                                                 onclick="openModal(this.src)">
                                        <?php else: ?>
                                            <span style="color: #ccc; font-size: 0.7rem; font-weight: bold;">SEM FOTO</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?php echo date('d/m/Y', strtotime($r['data_hora'])); ?></strong><br>
                                        <span style="color: var(--cpxb-blue, #1565c0); font-weight: bold;"><?php echo date('H:i:s', strtotime($r['data_hora'])); ?></span>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($r['funcionario_nome']); ?></strong><br>
                                        <span style="color: #666; font-size: 0.85rem; font-family: monospace;">ID: <?php echo htmlspecialchars($r['funcionario_token']); ?></span>
                                    </td>
                                    <td style="text-align: center;">
                                        <?php echo $tipos_amigaveis[$r['tipo_registro']] ?? htmlspecialchars($r['tipo_registro']); ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($r['latitude']) && !empty($r['longitude'])): ?>
                                            <a href="https://www.google.com/maps?q=<?php echo $r['latitude'] . ',' . $r['longitude']; ?>" target="_blank" class="gps-link">
                                                📍 Ver no Mapa
                                            </a>
                                        <?php else: ?>
                                            <span style="color: #c62828; font-size: 0.75rem; font-weight: bold; background: #ffebee; padding: 2px 6px; border-radius: 4px;">GPS OFF</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align: center; color: #666; padding: 40px;">Nenhum registro de ponto localizado.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <div id="pontoModal" class="modal-ponto" onclick="closeModal()">
        <span class="modal-close">&times;</span>
        <img class="modal-content" id="imgExpanded">
    </div>

    <script>
        function openModal(src) {
            const modal = document.getElementById("pontoModal");
            const modalImg = document.getElementById("imgExpanded");
            modal.style.display = "flex";
            modalImg.src = src;
        }

        function closeModal() {
            document.getElementById("pontoModal").style.display = "none";
        }

        // Fechar com tecla ESC
        document.addEventListener('keydown', function(e) {
            if (e.key === "Escape") closeModal();
        });
    </script>
    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
</body>
</html>
