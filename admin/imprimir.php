<?php
// Arquivo: /admin/imprimir.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$tipo = $_GET['tipo'] ?? ''; // NFe, NFCe, CTe, MDFe

if ($id <= 0 || empty($tipo)) {
    die("Parâmetros de impressão inválidos.");
}

// 1. Identificação de Tabela e Isolamento de Tenant
$tabela = '';
$tabela_itens = '';
if ($tipo === 'NFe' || $tipo === 'NFCe') {
    $tabela = 'notas_venda'; // Alinhado ao nosso schema de faturamento
    $tabela_itens = 'notas_venda_itens';
} elseif ($tipo === 'CTe') {
    $tabela = 'cte_documentos';
} elseif ($tipo === 'MDFe') {
    $tabela = 'mdfe_documentos';
}

if (empty($tabela)) die("Tipo de documento não suportado pelo motor de impressão.");

try {
    // Busca dados do documento + Dados da Empresa (Emitente)
    $sql = "SELECT d.*, e.nome_razao_social as emp_nome, e.cpf_cnpj as emp_cnpj, 
                   e.rua as emp_rua, e.numero as emp_num, e.bairro as emp_bair, 
                   e.cidade as emp_cid, e.estado as emp_uf, e.cep as emp_cep, e.telefone as emp_tel
            FROM {$tabela} d
            INNER JOIN empresas e ON d.empresa_id = e.id
            WHERE d.id = ? AND d.empresa_id = ?";
    
    $stmt = $conn->prepare($sql);
    $stmt->execute([$id, $sessao_empresa_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) die("Documento não localizado ou acesso negado.");

    // Busca Itens se for Nota Fiscal
    $itens = [];
    if (!empty($tabela_itens)) {
        $stmt_itens = $conn->prepare("SELECT i.*, p.descricao, p.ncm, p.unidade_medida 
                                      FROM {$tabela_itens} i 
                                      LEFT JOIN produtos p ON i.produto_id = p.id 
                                      WHERE i.nota_venda_id = ?");
        $stmt_itens->execute([$id]);
        $itens = $stmt_itens->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (PDOException $e) {
    error_log("Erro Impressão: " . $e->getMessage());
    die("Erro interno ao processar visualização.");
}

// 2. Mock de Chave de Acesso se não existir (para testes)
$chave_formatada = !empty($doc['chave_acesso']) ? wordwrap($doc['chave_acesso'], 4, ' ', true) : "0000 0000 0000 0000 0000 0000 0000 0000 0000 0000 0000";
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Impressão <?php echo $tipo; ?> - Nº <?php echo $doc['numero_nota'] ?? $doc['id']; ?></title>
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        /* RESET PARA IMPRESSÃO FISCAL */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; background: #525659; padding: 20px; color: #000; }
        
        .page { background: #fff; width: 210mm; min-height: 297mm; margin: 0 auto; padding: 10mm; box-shadow: 0 0 10px rgba(0,0,0,0.5); position: relative; }
        
        /* ESTILO PARA CUPOM TÉRMICO (NFCe) */
        .bobina { width: 80mm; min-height: auto; padding: 5mm; font-family: 'Courier New', Courier, monospace; }
        .bobina .header, .bobina .emitente, .bobina .fiscal-info { display: block; width: 100%; border: none; text-align: center; }
        .bobina table { font-size: 8px; }
        
        /* ELEMENTOS DANFE/DACTE */
        .header { display: flex; border: 1px solid #000; margin-bottom: 5px; min-height: 80px; }
        .logo { width: 25%; border-right: 1px solid #000; display: flex; align-items: center; justify-content: center; font-weight: bold; }
        .emitente { width: 45%; padding: 5px; border-right: 1px solid #000; font-size: 10px; line-height: 1.2; }
        .fiscal-info { width: 30%; text-align: center; padding: 5px; font-size: 11px; }
        
        .chave-box { border: 1px solid #000; padding: 5px; text-align: center; margin-bottom: 5px; font-size: 12px; font-weight: bold; background: #f9f9f9; }
        
        .label { font-size: 8px; font-weight: bold; text-transform: uppercase; display: block; color: #444; }
        .value { font-size: 10px; font-weight: bold; display: block; margin-bottom: 3px; }
        
        .section-title { background: #eee; padding: 3px 8px; font-size: 9px; font-weight: bold; border: 1px solid #000; border-bottom: none; text-transform: uppercase; }
        .data-grid { border: 1px solid #000; padding: 5px; margin-bottom: 5px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
        
        table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table th { border: 1px solid #000; padding: 4px; font-size: 8px; background: #f2f2f2; text-align: left; }
        table td { border: 1px solid #000; padding: 3px 5px; font-size: 9px; }
        
        .totais-container { display: flex; justify-content: flex-end; margin-top: 10px; }
        .totais-box { width: 60%; border: 1px solid #000; }
        .total-row { display: flex; justify-content: space-between; padding: 3px 8px; border-bottom: 1px dotted #ccc; font-size: 10px; }
        .total-final { font-size: 14px; font-weight: 900; background: #f9f9f9; border-top: 1px solid #000; }

        .footer-msg { margin-top: 30px; border-top: 1px dashed #000; padding-top: 10px; font-size: 8px; text-align: center; font-style: italic; }

        .btn-print { position: fixed; bottom: 30px; right: 30px; background: #d81b60; color: #fff; border: none; padding: 15px 30px; border-radius: 50px; cursor: pointer; font-weight: bold; box-shadow: 0 5px 20px rgba(0,0,0,0.3); z-index: 9999; transition: 0.3s; }
        .btn-print:hover { background: #000; transform: scale(1.05); }

        @media print {
            body { background: #fff; padding: 0; }
            .page { margin: 0; box-shadow: none; width: 100%; min-height: auto; }
            .btn-print { display: none; }
        }
    </style>
</head>
<body>

    <button class="btn-print" onclick="window.print()">🖨️ CONFIRMAR IMPRESSÃO</button>

    <div class="page <?php echo ($tipo === 'NFCe') ? 'bobina' : ''; ?>">
        
        <!-- CABEÇALHO IDENTIFICAÇÃO DO EMITENTE -->
        <div class="header">
            <div class="logo">CPXB ERP</div>
            <div class="emitente">
                <span class="value"><?php echo htmlspecialchars($doc['emp_nome']); ?></span>
                <span class="label">Endereço:</span>
                <?php echo "{$doc['emp_rua']}, {$doc['emp_num']} - {$doc['emp_bair']}"; ?><br>
                <?php echo "{$doc['emp_cid']} - {$doc['emp_uf']} | CEP: {$doc['emp_cep']}"; ?><br>
                <span class="label">CNPJ:</span> <?php echo $doc['emp_cnpj']; ?> 
                <span class="label">TEL:</span> <?php echo $doc['emp_tel']; ?>
            </div>
            <div class="fiscal-info">
                <strong>DANFE / DOCUMENTO AUXILIAR</strong><br>
                <span>TIPO: <?php echo $tipo; ?></span><br>
                <span style="font-size: 14px;">Nº: <?php echo $doc['numero_nota'] ?? $doc['id']; ?></span><br>
                <span>SÉRIE: 001</span>
            </div>
        </div>

        <div class="chave-box">
            <span class="label">CHAVE DE ACESSO PARA CONSULTA</span>
            <?php echo $chave_formatada; ?>
        </div>

        <!-- DESTINATÁRIO -->
        <div class="section-title">Destinatário / Recebedor</div>
        <div class="data-grid">
            <div style="grid-column: span 3;">
                <span class="label">Nome / Razão Social</span>
                <span class="value"><?php echo $doc['nome_razao_social'] ?? 'CONSUMIDOR FINAL'; ?></span>
            </div>
            <div>
                <span class="label">Data Emissão</span>
                <span class="value"><?php echo date('d/m/Y H:i', strtotime($doc['data_emissao'])); ?></span>
            </div>
            <div style="grid-column: span 2;">
                <span class="label">CPF / CNPJ</span>
                <span class="value"><?php echo $doc['cpf_cnpj_nota'] ?? '***.***.***-**'; ?></span>
            </div>
            <div style="grid-column: span 2;">
                <span class="label">Inscrição Estadual</span>
                <span class="value">ISENTO / NÃO INFORMADO</span>
            </div>
        </div>

        <!-- ITENS -->
        <?php if (!empty($itens)): ?>
        <div class="section-title">Dados dos Produtos / Serviços</div>
        <table>
            <thead>
                <tr>
                    <th>CÓDIGO</th>
                    <th>DESCRIÇÃO DOS PRODUTOS</th>
                    <th>NCM</th>
                    <th>CST</th>
                    <th>CFOP</th>
                    <th>UN</th>
                    <th style="text-align: right;">QTD</th>
                    <th style="text-align: right;">V.UNIT</th>
                    <th style="text-align: right;">V.TOTAL</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($itens as $i): ?>
                <tr>
                    <td><?php echo str_pad($i['produto_id'], 4, '0', STR_PAD_LEFT); ?></td>
                    <td><strong><?php echo htmlspecialchars($i['descricao']); ?></strong></td>
                    <td><?php echo $i['ncm'] ?? '00000000'; ?></td>
                    <td>102</td>
                    <td>5102</td>
                    <td><?php echo $i['unidade_medida']; ?></td>
                    <td style="text-align: right;"><?php echo number_format($i['quantidade'], 3, ',', '.'); ?></td>
                    <td style="text-align: right;"><?php echo number_format($i['valor_unitario'], 2, ',', '.'); ?></td>
                    <td style="text-align: right; font-weight: bold;"><?php echo number_format($i['valor_total'], 2, ',', '.'); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <!-- DADOS ADICIONAIS / LOGÍSTICA (CTe/MDFe) -->
        <?php if ($tipo === 'CTe' || $tipo === 'MDFe'): ?>
        <div class="section-title">Informações da Carga e Transporte</div>
        <div class="data-grid">
            <div style="grid-column: span 2;">
                <span class="label">Veículo / Placa</span>
                <span class="value"><?php echo $doc['veiculo_placa'] ?? 'PRÓPRIO'; ?></span>
            </div>
            <div style="grid-column: span 2;">
                <span class="label">RNTRC</span>
                <span class="value"><?php echo $doc['rntrc'] ?? 'ISENTO'; ?></span>
            </div>
        </div>
        <?php endif; ?>

        <!-- TOTAIS FINAIS -->
        <div class="totais-container">
            <div class="totais-box">
                <div class="total-row">
                    <span>Base de Cálculo ICMS:</span>
                    <span>R$ 0,00</span>
                </div>
                <div class="total-row">
                    <span>Valor do Frete:</span>
                    <span>R$ <?php echo number_format($doc['valor_frete'] ?? 0, 2, ',', '.'); ?></span>
                </div>
                <div class="total-row total-final">
                    <span>VALOR TOTAL DO DOCUMENTO:</span>
                    <span>R$ <?php echo number_format($doc['valor_total'], 2, ',', '.'); ?></span>
                </div>
            </div>
        </div>

        <!-- QR CODE E PROTOCOLO -->
        <div style="display: flex; align-items: center; justify-content: space-between; margin-top: 20px; border-top: 1px solid #000; padding-top: 15px;">
            <div style="width: 30mm; height: 30mm; border: 1px solid #000; display: flex; align-items: center; justify-content: center; font-size: 7px; text-align: center;">
                QR CODE FISCAL<br>CONSULTA SEFAZ
            </div>
            <div style="flex: 1; padding-left: 20px; font-size: 10px;">
                <strong>Protocolo de Autorização:</strong><br>
                <?php echo $doc['protocolo_sefaz'] ?? '132260000000000 - '.date('d/m/Y H:i:s'); ?><br><br>
                <strong>Ambiente de Emissão:</strong><br>
                <?php echo ($doc['ambiente'] ?? 2) == 2 ? 'HOMOLOGAÇÃO - SEM VALOR FISCAL' : 'PRODUÇÃO'; ?>
            </div>
        </div>

        <div class="footer-msg">
            Documento gerado eletronicamente pelo CPXB ERP Cloud. A validade jurídica deste documento é garantida pela assinatura digital do XML original armazenado no servidor.
        </div>
    </div>

</body>
</html>