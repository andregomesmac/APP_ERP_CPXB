<?php
// Ponto.php

// Processamento do Backend embutido (Single-File)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if ($input && isset($input['acao']) && $input['acao'] === 'registrar_ponto_alfa') {
        header('Content-Type: application/json');
        
        require_once '../config/config.php';
        require_once '../config/database.php';
        
        try {
            $db = new Database();
            $conn = $db->getConnection();
            
            $codigo = trim($input['funcionario_token'] ?? '');
            $foto_b64 = $input['foto'] ?? '';
            $lat = !empty($input['latitude']) ? $input['latitude'] : null;
            $lon = !empty($input['longitude']) ? $input['longitude'] : null;
            
            if (empty($codigo)) throw new Exception("Código não informado.");
            
            $stmt = $conn->prepare("
                SELECT u.id, u.nome, u.empresa_id, e.token_hex 
                FROM usuarios u 
                INNER JOIN empresas e ON u.empresa_id = e.id 
                WHERE u.token_ponto = ? AND u.status = 'ativo'
            ");
            $stmt->execute([$codigo]);
            $func = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$func) throw new Exception("Funcionário não localizado ou inativo.");

            // =========================================================
            // LÓGICA DE NEGÓCIO: SEQUÊNCIA E PENDÊNCIAS
            // =========================================================
            $notificar_rh = false;

            // 1. Verifica se houve falha no fechamento do dia anterior
            $stmtLastDay = $conn->prepare("
                SELECT DATE(data_hora) as last_date 
                FROM ponto_registros 
                WHERE funcionario_token = ? AND DATE(data_hora) < CURDATE() 
                ORDER BY data_hora DESC LIMIT 1
            ");
            $stmtLastDay->execute([$codigo]);
            $lastDay = $stmtLastDay->fetch(PDO::FETCH_ASSOC);

            if ($lastDay) {
                $dataAnterior = $lastDay['last_date'];
                
                $stmtCountLast = $conn->prepare("
                    SELECT COUNT(*) as qtd 
                    FROM ponto_registros 
                    WHERE funcionario_token = ? AND DATE(data_hora) = ?
                ");
                $stmtCountLast->execute([$codigo, $dataAnterior]);
                $qtdAnterior = (int)$stmtCountLast->fetchColumn();

                // Se bateu 1, 2 ou 3 pontos no último dia, não fechou o ciclo
                if ($qtdAnterior > 0 && $qtdAnterior < 4) {
                    $notificar_rh = true;
                    try {
                        $stmtUpdate = $conn->prepare("UPDATE ponto_registros SET status = 'pendente' WHERE funcionario_token = ? AND DATE(data_hora) = ?");
                        $stmtUpdate->execute([$codigo, $dataAnterior]);
                    } catch (Exception $e) {
                        // Silencia o erro caso a coluna 'status' não exista no banco
                        // A notificação visual de RH continuará funcionando no frontend.
                    }
                }
            }

            // 2. Define dinamicamente o tipo de ponto atual baseado na quantidade de registros de HOJE
            $stmtToday = $conn->prepare("
                SELECT COUNT(*) as qtd 
                FROM ponto_registros 
                WHERE funcionario_token = ? AND DATE(data_hora) = CURDATE()
            ");
            $stmtToday->execute([$codigo]);
            $qtdHoje = (int)$stmtToday->fetchColumn();

            $tipo = '';
            $tipo_nome = '';

            switch ($qtdHoje) {
                case 0: $tipo = 'entrada'; $tipo_nome = 'ENTRADA'; break;
                case 1: $tipo = 'pausa_inicio'; $tipo_nome = 'INTERVALO'; break;
                case 2: $tipo = 'pausa_fim'; $tipo_nome = 'RETORNO'; break;
                case 3: $tipo = 'saida'; $tipo_nome = 'SAÍDA'; break;
                default: throw new Exception("Todos os registros de hoje já foram realizados.");
            }
            // =========================================================

            // Processamento da Foto
            $foto_path = '';
            if (!empty($foto_b64)) {
                $b64 = explode(',', $foto_b64);
                $bin = base64_decode(isset($b64[1]) ? $b64[1] : $b64[0]);
                $dir = __DIR__ . '/../storage/ponto/';
                if (!is_dir($dir)) mkdir($dir, 0777, true);
                
                $filename = 'evt_' . date('Ymd_His') . '_' . $codigo . '.jpg';
                $filepath = $dir . $filename;
                
                if (file_put_contents($filepath, $bin)) {
                    $foto_path = '/storage/ponto/' . $filename; 
                }
            }
            
            // Inserção do Registro Dinâmico
            $sql = "INSERT INTO ponto_registros 
                    (empresa_token, funcionario_token, tipo_registro, data_hora, foto_path, latitude, longitude) 
                    VALUES (?, ?, ?, NOW(), ?, ?, ?)";
            $stmtIns = $conn->prepare($sql);
            $stmtIns->execute([
                $func['token_hex'],
                $codigo,
                $tipo, // Tipo injetado dinamicamente pela regra
                $foto_path,
                $lat,
                $lon
            ]);
            
            echo json_encode([
                'status' => 'success', 
                'nome' => $func['nome'],
                'tipo_nome' => $tipo_nome,
                'notificar_rh' => $notificar_rh
            ]);
            exit;
            
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Terminal de Ponto | CPXB ERP</title>
    <style>
        :root {
            --cpxb-blue: #1565c0;
            --cpxb-pink: #d81b60;
            --bg-dark: #1c252a;
            --card-bg: #263238;
            --success: #66bb6a;
            --error: #ff5252;
            --warning: #ffb300;
            --text-dim: #90a4ae;
        }

        body {
            margin: 0; padding: 0;
            background-color: var(--bg-dark);
            color: #eceff1;
            font-family: 'Segoe UI', Roboto, sans-serif;
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            min-height: 100vh;
        }

        .container { width: 100%; max-width: 500px; padding: 15px; box-sizing: border-box; }

        .nav-back { text-align: left; margin-bottom: 10px; }
        .btn-back {
            background: rgba(255,255,255,0.05);
            color: var(--text-dim);
            text-decoration: none;
            font-size: 0.8rem;
            padding: 8px 15px;
            border-radius: 20px;
            border: 1px solid #37474f;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .header { text-align: center; margin-bottom: 15px; }
        #hora { font-size: 4rem; font-weight: 900; color: var(--success); font-family: monospace; line-height: 1; }
        #data { font-size: 1rem; color: var(--text-dim); text-transform: uppercase; margin-top: 5px; letter-spacing: 1px; }

        .cam-preview {
            width: 130px; height: 130px;
            margin: 0 auto 15px;
            border-radius: 50%;
            border: 3px solid var(--cpxb-blue);
            overflow: hidden;
            background: #000;
        }
        #video { width: 100%; height: 100%; object-fit: cover; transform: scaleX(-1); }

        .ponto-card {
            background: var(--card-bg);
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
        }

        .display-input {
            width: 100%;
            background: #1c252a;
            border: 2px solid var(--cpxb-blue);
            border-radius: 8px;
            padding: 12px;
            font-size: 2rem;
            color: #fff;
            text-align: center;
            font-weight: 900;
            margin-bottom: 15px;
            letter-spacing: 10px;
            text-transform: uppercase;
            box-sizing: border-box;
        }

        .keyboard { display: grid; grid-template-columns: repeat(6, 1fr); gap: 5px; }
        .btn-key { background: #37474f; border: none; color: white; padding: 15px 0; font-size: 1rem; font-weight: bold; border-radius: 4px; cursor: pointer; }
        .btn-clear { background: #b71c1c; font-size: 0.8rem; }
        
        .btn-confirm { 
            grid-column: span 6; 
            background: var(--cpxb-pink); 
            padding: 20px; 
            margin-top: 15px; 
            font-size: 1.2rem; 
            font-weight: bold;
            text-transform: uppercase;
            border-radius: 8px;
            border: none;
            color: white;
            cursor: pointer;
        }
        .btn-confirm:disabled { background: #546e7a; opacity: 0.6; }

        /* Estilização aprimorada para exibir quebras de linha nas notificações de RH */
        #status { 
            margin-top: 15px; 
            font-weight: bold; 
            text-align: center; 
            min-height: 2.5em; 
            font-size: 0.9rem; 
            white-space: pre-wrap; 
        }
    </style>
</head>
<body>

    <div class="container">
        <div class="nav-back">
            <a href="https://erp.cpxb.com.br/login" class="btn-back">⬅ Voltar ao Login</a>
        </div>

        <div class="header">
            <div id="hora">00:00:00</div>
            <div id="data">---</div>
        </div>

        <div class="cam-preview">
            <video id="video" autoplay playsinline muted></video>
        </div>

        <div class="ponto-card">
            <!-- Botões de seleção removidos daqui. Dinamismo no backend -->
            
            <input type="text" id="pontoCode" class="display-input" placeholder="----" maxlength="4" readonly>
            
            <div class="keyboard">
                <?php for($i=1; $i<=9; $i++) echo "<button class='btn-key' onclick='k(\"$i\")'>$i</button>"; ?>
                <button class="btn-key" onclick="k('0')">0</button>
                <script>
                    "ABCDEFGHIJKLMNOPQRSTUVWXYZ".split("").forEach(l => {
                        document.write(`<button class="btn-key" onclick="k('${l}')">${l}</button>`);
                    });
                </script>
                <button class="btn-key btn-clear" onclick="clr()" style="grid-column: span 2;">LIMPAR</button>
                <button class="btn-key" onclick="back()" style="grid-column: span 1;">⌫</button>
                <button id="btnSubmit" class="btn-confirm" onclick="submitPonto()">Confirmar Registro</button>
            </div>
        </div>
        <div id="status"></div>
        <canvas id="snapshot" style="display:none;"></canvas>
    </div>

    <script>
        let code = '';
        let lastCoords = { lat: null, lon: null };
        const video = document.getElementById('video');
        const status = document.getElementById('status');

        async function init() {
            const updateClock = () => {
                const n = new Date();
                document.getElementById('hora').innerText = n.toLocaleTimeString('pt-BR');
                document.getElementById('data').innerText = n.toLocaleDateString('pt-BR', {weekday:'long', day:'2-digit', month:'long'});
            };
            setInterval(updateClock, 1000); updateClock();

            getGPS();

            try {
                const s = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "user" }, audio: false });
                video.srcObject = s;
            } catch (e) {
                printMsg('ERRO: PERMITA A CÂMERA', 'var(--error)');
            }
        }

        function getGPS() {
            if ("geolocation" in navigator) {
                navigator.geolocation.getCurrentPosition(
                    (p) => { lastCoords = { lat: p.coords.latitude, lon: p.coords.longitude }; },
                    (e) => { console.warn("GPS Pre-check failed:", e.message); },
                    { enableHighAccuracy: true, timeout: 5000 }
                );
            }
        }

        function k(v) { if(code.length < 4) { code += v; document.getElementById('pontoCode').value = code; } }
        function clr() { code = ''; document.getElementById('pontoCode').value = ''; printMsg('', ''); }
        function back() { code = code.slice(0, -1); document.getElementById('pontoCode').value = code; }

        async function submitPonto() {
            if(code.length < 4) return printMsg('DIGITE OS 4 DÍGITOS', 'var(--error)');
            
            const btn = document.getElementById('btnSubmit');
            btn.disabled = true;
            printMsg('OBTENDO LOCALIZAÇÃO...', 'var(--text-dim)');

            try {
                const pos = await new Promise((res, rej) => {
                    navigator.geolocation.getCurrentPosition(res, rej, { 
                        enableHighAccuracy: true, 
                        timeout: 8000, 
                        maximumAge: 0 
                    });
                });
                lastCoords.lat = pos.coords.latitude;
                lastCoords.lon = pos.coords.longitude;
            } catch(e) {
                console.error("GPS Error:", e);
            }

            const canvas = document.getElementById('snapshot');
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            canvas.getContext('2d').drawImage(video, 0, 0);
            const imgData = canvas.toDataURL('image/jpeg', 0.6);

            try {
                printMsg('ENVIANDO...', 'var(--text-dim)');
                const res = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ 
                        acao: 'registrar_ponto_alfa', 
                        funcionario_token: code,
                        foto: imgData, 
                        latitude: lastCoords.lat, 
                        longitude: lastCoords.lon 
                    })
                });
                
                const data = await res.json();
                if(data.status === 'success') {
                    if(data.notificar_rh) {
                        printMsg(`SUCESSO: ${data.nome.toUpperCase()} (${data.tipo_nome})\n⚠ CICLO ANTERIOR INCOMPLETO. PROCURE O RH.`, 'var(--warning)');
                        setTimeout(clr, 6000); // 6 segundos para dar tempo de ler o alerta
                    } else {
                        printMsg(`SUCESSO: ${data.nome.toUpperCase()} - REGISTRO: ${data.tipo_nome}`, 'var(--success)');
                        setTimeout(clr, 3000);
                    }
                } else {
                    printMsg(data.message.toUpperCase(), 'var(--error)');
                    setTimeout(clr, 3000);
                }
            } catch (err) {
                printMsg('ERRO DE CONEXÃO', 'var(--error)');
            } finally {
                btn.disabled = false;
            }
        }

        function printMsg(m, c) { status.innerText = m; status.style.color = c; }
        window.onload = init;
    </script>
</body>
</html>