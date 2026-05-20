<?php
/**
 * CPXB ERP - Landing Page Profissional
 * Desenvolvido por CPXB Soluções - 100% Capixaba
 */

error_reporting(0);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/config.php';

if (!defined('BASE_URL')) {
    // Fallback caso acesse direto para testes visuais fora do ambiente
    define('BASE_URL', '');
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CPXB ERP | Gestão Inteligente Capixaba</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/logo.png" type="image/png">
    <style>
        :root {
            --cpxb-blue: #1565c0;
            --cpxb-pink: #d81b60;
            --cpxb-black: #212121;
            --cpxb-white: #ffffff;
            --bg-light: #f4f7f6;
            --bg-gray: #eef2f5;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        body, html { width: 100%; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: var(--bg-light); scroll-behavior: smooth; overflow-x: hidden; color: #333; }

        .landing-bg {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background-image: url('<?php echo BASE_URL; ?>/assets/logo.png');
            background-repeat: no-repeat; background-position: center center;
            background-size: 50%; opacity: 0.05; z-index: -1;
        }

        .container { max-width: 1200px; margin: 0 auto; width: 100%; padding: 0 20px; }

        /* HEADER */
        .landing-header {
            background-color: var(--cpxb-white) !important;
            border-bottom: 4px solid var(--cpxb-pink);
            display: flex; justify-content: space-between; align-items: center;
            padding: 15px 20px; position: sticky; top: 0; z-index: 1000;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            width: 100%;
        }

        .landing-brand { display: flex; align-items: center; text-decoration: none; }
        .landing-brand h1 { color: var(--cpxb-blue); font-size: 1.6rem; font-weight: 800; margin: 0; }
        .landing-brand h1 span { color: var(--cpxb-black); }
        .header-logo { max-height: 40px; margin-right: 15px; }

        .landing-nav { display: flex; gap: 25px; align-items: center; }
        .landing-nav a { color: var(--cpxb-blue); text-decoration: none; font-weight: bold; transition: 0.3s; }
        .landing-nav a:hover { color: var(--cpxb-pink); }

        .btn-login-header {
            background-color: var(--cpxb-blue); color: #fff !important;
            padding: 10px 25px; border-radius: 4px; box-shadow: 0 4px 6px rgba(21, 101, 192, 0.2);
            text-align: center;
        }
        .btn-login-header:hover { background-color: var(--cpxb-black); transform: translateY(-2px); }

        /* MENU HAMBÚRGUER (MOBILE) */
        .mobile-menu-btn {
            display: none;
            background: none;
            border: none;
            font-size: 2rem;
            color: var(--cpxb-blue);
            cursor: pointer;
            z-index: 1001;
        }

        /* HERO */
        .hero-banner { text-align: center; padding: 60px 20px; max-width: 1000px; margin: 0 auto; width: 100%; }
        .trial-badge {
            background-color: var(--cpxb-pink); color: white; padding: 6px 18px;
            border-radius: 20px; font-size: 0.85rem; font-weight: 800; display: inline-block; margin-bottom: 15px;
            letter-spacing: 1px;
        }
        .hero-banner h1 { font-size: 3.5rem; color: var(--cpxb-black); font-weight: 900; line-height: 1.1; margin-bottom: 20px; }
        .hero-banner p { font-size: 1.3rem; color: #555; margin-bottom: 30px; line-height: 1.6; max-width: 800px; margin-left: auto; margin-right: auto; }

        .hero-btns { display: flex; justify-content: center; flex-wrap: wrap; gap: 20px; width: 100%; margin-bottom: 10px; }
        .btn-cta { padding: 18px 30px; border-radius: 6px; font-weight: 800; text-decoration: none; font-size: 1.1rem; transition: 0.3s; display: inline-block; }
        .btn-main { background: var(--cpxb-pink); color: #fff; box-shadow: 0 10px 20px rgba(216, 27, 96, 0.3); border: 2px solid var(--cpxb-pink); }
        .btn-main:hover { background: var(--cpxb-black); border-color: var(--cpxb-black); transform: translateY(-3px); }
        .btn-sec { border: 2px solid var(--cpxb-blue); color: var(--cpxb-blue); background: transparent; }
        .btn-sec:hover { background: var(--cpxb-blue); color: #fff; transform: translateY(-3px); }
        
        /* IMAGEM DOWNLOAD APP */
        .btn-app-download {
            display: inline-block;
            transition: transform 0.3s ease, filter 0.3s ease;
            margin-top: 0px; /* Distância de 15px do vídeo */
        }
        .btn-app-download img {
            height: 180px; 
            width: auto;
            object-fit: contain;
        }
        .btn-app-download:hover {
            transform: translateY(-5px) scale(1.03);
            filter: brightness(1.1);
        }

        .video-container {
            margin-top: 30px;
            max-width: 800px;
            margin-left: auto;
            margin-right: auto;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 15px 40px rgba(0,0,0,0.2);
            border: 5px solid #fff;
            background: #000;
        }

        /* SECTIONS GERAIS */
        .section-pad { padding: 80px 0; }
        .bg-white { background-color: var(--cpxb-white); }
        .section-title { text-align: center; font-size: 2.2rem; font-weight: 900; color: var(--cpxb-blue); margin-bottom: 20px; }
        .section-subtitle { text-align: center; font-size: 1.1rem; color: #666; margin-bottom: 50px; max-width: 700px; margin-left: auto; margin-right: auto; }

        /* MODULES / FEATURES */
        .features-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 30px; }
        .feature-card { background: #fff; padding: 30px; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.05); transition: 0.3s; border-bottom: 4px solid transparent; }
        .feature-card:hover { transform: translateY(-5px); border-bottom: 4px solid var(--cpxb-blue); box-shadow: 0 15px 35px rgba(21, 101, 192, 0.1); }
        .feature-icon { width: 60px; height: 60px; background: rgba(21, 101, 192, 0.1); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.8rem; color: var(--cpxb-blue); margin-bottom: 20px; }
        .feature-card h3 { font-size: 1.3rem; color: var(--cpxb-black); margin-bottom: 15px; font-weight: 800; }
        .feature-card p { font-size: 0.95rem; color: #666; line-height: 1.6; }

        /* VANTAGENS / BENEFITS */
        .benefits-wrap { display: flex; align-items: center; gap: 50px; flex-wrap: wrap; }
        .benefits-content { flex: 1; min-width: 300px; }
        .benefit-item { display: flex; gap: 15px; margin-bottom: 25px; }
        .benefit-item .icon { color: var(--cpxb-pink); font-size: 1.5rem; margin-top: 2px; }
        .benefit-item h4 { font-size: 1.2rem; color: var(--cpxb-blue); margin-bottom: 5px; }
        .benefit-item p { color: #555; font-size: 0.95rem; line-height: 1.5; }
        .benefits-image { flex: 1; min-width: 300px; text-align: center; background: var(--cpxb-blue); padding: 40px; border-radius: 20px; color: white; }
        .benefits-image h3 { font-size: 2rem; margin-bottom: 15px; }

        /* SEGMENTOS */
        .search-wrapper { position: relative; width: 100%; max-width: 600px; margin: 0 auto 40px auto; }
        .search-wrapper svg { position: absolute; top: 50%; left: 18px; transform: translateY(-50%); pointer-events: none; color: var(--cpxb-blue); }
        #search-segmentos { width: 100%; padding: 16px 20px 16px 50px; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; font-size: 1rem; border: 2px solid transparent; border-radius: 30px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); outline: none; transition: 0.3s; }
        #search-segmentos:focus { border-color: var(--cpxb-blue); box-shadow: 0 4px 20px rgba(21, 101, 192, 0.15); }
        
        .segmentos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 20px; width: 100%; }
        
        .item-segmento { 
            background: #fff; 
            border-radius: 12px; 
            padding: 25px 15px; 
            text-align: center; 
            text-decoration: none; 
            color: var(--cpxb-black); 
            box-shadow: 0 4px 10px rgba(0,0,0,0.03); 
            transition: all 0.3s ease; 
            border: 3px solid var(--cpxb-blue); 
            display: flex; 
            flex-direction: column; 
            align-items: center; 
            justify-content: center; 
            gap: 15px; 
        }
        
        .item-segmento:hover { 
            transform: translateY(-5px); 
            border-color: var(--cpxb-blue); 
            box-shadow: 0 10px 20px rgba(21, 101, 192, 0.2); 
        }
        
        .segmento-icon { 
            font-size: 2.5rem; 
            line-height: 1; 
            filter: grayscale(100%); 
            opacity: 0.7; 
            transition: all 0.3s ease; 
        }
        
        .item-segmento:hover .segmento-icon {
            filter: grayscale(0%); 
            opacity: 1; 
        }
        
        .item-segmento p { font-size: 0.95rem; font-weight: 600; margin: 0; }
        
        .btn-load-more { display: block; margin: 40px auto 0 auto; padding: 15px 40px; font-size: 1rem; font-weight: bold; color: #fff; background-color: var(--cpxb-blue); border: none; border-radius: 30px; cursor: pointer; transition: 0.3s ease; box-shadow: 0 4px 10px rgba(21, 101, 192, 0.2); }
        .btn-load-more:hover { background-color: var(--cpxb-black); transform: translateY(-2px); }
        .d-none { display: none !important; }

        /* PRICING GRID */
        .pricing-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 30px; align-items: stretch; }
        .plan-card { background: #fff; border-radius: 12px; padding: 50px 35px; box-shadow: 0 15px 35px rgba(0,0,0,0.05); border: 2px solid transparent; border-top: 6px solid var(--cpxb-blue); display: flex; flex-direction: column; height: 100%; transition: 0.4s ease-in-out; position: relative; }
        .plan-card:hover { border: 2px solid var(--cpxb-pink); border-top: 6px solid var(--cpxb-pink); transform: translateY(-10px); box-shadow: 0 20px 40px rgba(216, 27, 96, 0.15); }
        .plan-card.featured { border-top-color: var(--cpxb-pink); background: #fff; }
        .best-value { position: absolute; top: -18px; left: 50%; transform: translateX(-50%); background: var(--cpxb-pink); color: #fff; padding: 5px 20px; border-radius: 20px; font-weight: 800; font-size: 0.8rem; text-transform: uppercase; white-space: nowrap; }
        .plan-header { text-align: center; margin-bottom: 10px; }
        .plan-header h3 { font-size: 2rem; font-weight: 800; margin-bottom: 10px; }
        .price { font-size: 3rem; font-weight: 900; color: var(--cpxb-blue); line-height: 1; }
        .price span { font-size: 1rem; color: #888; font-weight: normal; }
        .plan-features { list-style: none; flex-grow: 1; margin-bottom: 20px; margin-top: 20px;}
        .plan-features li { padding: 12px 0; border-bottom: 1px solid #f0f0f0; font-size: 0.95rem; color: #444; display: flex; align-items: flex-start; }
        .plan-features li::before { content: '✓'; color: #2e7d32; font-weight: 900; margin-right: 12px; }
        .plan-features li strong { color: var(--cpxb-black); margin-right: 5px; }
        .feature-disabled { color: #bbb !important; text-decoration: line-through; }
        .feature-disabled::before { content: '✕' !important; color: #c62828 !important; }

        .btn-plan { display: block; width: 100%; padding: 18px; border-radius: 6px; text-align: center; font-weight: 800; text-decoration: none; transition: 0.3s; text-transform: uppercase; letter-spacing: 1px; }
        .btn-starter { background: #f8f9fa; color: var(--cpxb-blue); border: 2px solid var(--cpxb-blue); }
        .btn-starter:hover { background: var(--cpxb-blue); color: #fff; }
        .btn-essencial { background: var(--cpxb-blue); color: #fff; border: 2px solid var(--cpxb-blue); }
        .btn-essencial:hover { background: var(--cpxb-black); border-color: var(--cpxb-black); }
        .btn-premium { background: var(--cpxb-pink); color: #fff; border: 2px solid var(--cpxb-pink); }
        .btn-premium:hover { background: var(--cpxb-black); border-color: var(--cpxb-black); }

        /* FAQ */
        .faq-grid { max-width: 800px; margin: 0 auto; }
        .faq-item { background: #fff; margin-bottom: 15px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.03); padding: 20px; border-left: 4px solid var(--cpxb-blue); }
        .faq-item h4 { color: var(--cpxb-black); font-size: 1.1rem; margin-bottom: 10px; }
        .faq-item p { color: #666; font-size: 0.95rem; line-height: 1.5; }

        /* FOOTER */
        .main-footer { background: var(--cpxb-black); color: rgba(255,255,255,0.7); text-align: center; padding: 40px 20px; width: 100%; }
        .main-footer strong { color: #fff; }

        /* RESPONSIVIDADE E MENU MOBILE */
        @media (max-width: 992px) { 
            .hero-banner h1 { font-size: 2.8rem; } 
            .hero-banner p { font-size: 1.1rem; } 
        }
        
        @media (max-width: 768px) {
            .mobile-menu-btn { display: block; }
            
            .landing-nav { 
                display: none; 
                flex-direction: column; 
                width: 100%; 
                background: var(--cpxb-white);
                position: absolute;
                top: 74px; /* Altura do header */
                left: 0;
                padding: 20px;
                box-shadow: 0 10px 15px rgba(0,0,0,0.1);
                border-top: 1px solid #eee;
            }
            
            .landing-nav.active { display: flex; }
            
            .landing-nav a { padding: 15px 0; display: block; text-align: center; width: 100%; border-bottom: 1px solid #f0f0f0; }
            .landing-nav a:last-child { border-bottom: none; }
            .btn-login-header { width: 100%; margin-top: 10px; }
            
            .hero-banner { padding: 40px 15px; }
            .hero-banner h1 { font-size: 2.2rem; margin-bottom: 15px; }
            .hero-btns { flex-direction: column; gap: 15px; align-items: center; }
            .btn-cta { width: 100%; text-align: center; padding: 15px; }
            .pricing-grid { grid-template-columns: 1fr; gap: 40px; }
            .plan-card:hover { transform: none; }
            .section-pad { padding: 50px 0; }
        }
        
        @media (max-width: 480px) { 
            .hero-banner h1 { font-size: 1.8rem; } 
            .price { font-size: 2.5rem; } 
        }
    </style>
</head>
<body>

    <div class="landing-bg"></div>

    <header class="landing-header">
        <a href="#" class="landing-brand">
            <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo" onerror="this.style.display='none'">
            <h1>CPXB <span>ERP</span></h1>
        </a>
        
        <button class="mobile-menu-btn" id="btn-mobile-menu">☰</button>
        
        <nav class="landing-nav" id="main-nav">
            <a href="#funcionalidades">Funcionalidades</a>
            <a href="#segmentos">Segmentos</a>
            <a href="#planos">Planos</a>
            <a href="<?php echo BASE_URL; ?>/login/" class="btn-login-header">Entrar no Sistema</a>
        </nav>
    </header>

    <main>
        <section class="hero-banner">
            <div class="trial-badge">TECNOLOGIA 100% CAPIXABA</div>
            <h1>A Gestão que sua Empresa Merece.</h1>
            <p>Controle financeiro, faturamento fiscal automatizado e inteligência de estoque em uma única plataforma robusta, na nuvem e fácil de usar. Chega de planilhas bagunçadas.</p>
            
            <div class="hero-btns">
                <a href="#planos" class="btn-cta btn-main">Ver Planos e Preços</a>
                <a href="<?php echo BASE_URL; ?>/login/" class="btn-cta btn-sec">Acessar Meu Painel</a>
            </div>

            <div class="video-container">
                <video width="100%" autoplay muted loop playsinline oncontextmenu="return false;" controlsList="nodownload" disablepictureinpicture>
                    <source src="<?php echo BASE_URL; ?>/App.mp4" type="video/mp4">
                    Seu navegador não suporta a tag de vídeo. Recomendamos atualizar o seu navegador.
                </video>
            </div>

            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center;">
                <a href="<?php echo BASE_URL; ?>/erp_cpxb_v1.apk" download class="btn-app-download" title="Baixar App Android">
                    <img src="<?php echo BASE_URL; ?>/DownloadApk.png" alt="Baixar App Android">
                </a>
                <p style="font-size: 0.95rem; color: #888; font-weight: bold; margin-top: 5px;">*Versão do aplicativo para iOS em breve!</p>
            </div>

            <p style="font-style: italic; margin-top: 30px; color: #888; font-weight: bold;">"Trabalha e Confia"</p>
        </section>

        <section id="funcionalidades" class="section-pad bg-white">
            <div class="container">
                <h2 class="section-title">Tudo o que você precisa em um só lugar</h2>
                <p class="section-subtitle">Módulos integrados que conversam entre si para automatizar rotinas, reduzir erros e fazer sua empresa faturar mais.</p>
                
                <div class="features-grid">
                    <div class="feature-card">
                        <div class="feature-icon">🛒</div>
                        <h3>Vendas e PDV</h3>
                        <p>Frente de caixa (PDV) rápido e intuitivo. Faça orçamentos, gerencie pedidos de venda e tenha o controle total do seu balcão com poucos cliques.</p>
                    </div>
                    <div class="feature-card">
                        <div class="feature-icon">🧾</div>
                        <h3>Emissão de Notas Fiscais</h3>
                        <p>Emissão descomplicada de NF-e, NFC-e, NFS-e com cálculos automáticos. Inclui módulo nativo para logística com CT-e e MDF-e.</p>
                    </div>
                    <div class="feature-card">
                        <div class="feature-icon">💰</div>
                        <h3>Controle Financeiro</h3>
                        <p>Gestão completa de contas a pagar e receber, fluxo de caixa em tempo real, relatórios de DRE e conciliação fácil. O dinheiro da sua empresa sob controle.</p>
                    </div>
                    <div class="feature-card">
                        <div class="feature-icon">📦</div>
                        <h3>Gestão de Estoque</h3>
                        <p>Controle de inventário inteligente. Entrada automática via importação de XML da nota de compra, controle de saldos e auditoria detalhada.</p>
                    </div>
                    <div class="feature-card">
                        <div class="feature-icon">👥</div>
                        <h3>RH e Ponto Digital</h3>
                        <p>Controle estratégico de recursos humanos com sistema de ponto digital integrado, facilitando o fechamento da folha e a gestão da equipe.</p>
                    </div>
                    <div class="feature-card">
                        <div class="feature-icon">📊</div>
                        <h3>Relatórios e BI</h3>
                        <p>Tome decisões baseadas em dados reais. Painéis gerenciais com projeções de receitas, despesas e os produtos mais vendidos do seu negócio.</p>
                    </div>
                </div>
            </div>
        </section>

        <section id="vantagens" class="section-pad">
            <div class="container">
                <div class="benefits-wrap">
                    <div class="benefits-content">
                        <h2 class="section-title" style="text-align: left;">Por que escolher o CPXB ERP?</h2>
                        <p style="margin-bottom: 30px; color: #555; font-size: 1.1rem;">Desenvolvido com o rigor e a força do trabalho capixaba, nosso sistema é a ponte entre a desorganização e o crescimento acelerado.</p>
                        
                        <div class="benefit-item">
                            <div class="icon">☁️</div>
                            <div>
                                <h4>Sistema 100% em Nuvem</h4>
                                <p>Acesse as informações da sua empresa de qualquer computador, tablet ou celular. Seus dados sempre disponíveis e atualizados em tempo real.</p>
                            </div>
                        </div>
                        <div class="benefit-item">
                            <div class="icon">🔒</div>
                            <div>
                                <h4>Segurança e Certificação</h4>
                                <p>Rotinas de backup automáticas e segurança de nível bancário. Compatível com Certificado Digital A1 local para assinaturas ágeis.</p>
                            </div>
                        </div>
                        <div class="benefit-item">
                            <div class="icon">🤝</div>
                            <div>
                                <h4>Suporte Humanizado</h4>
                                <p>Diga adeus aos robôs que não resolvem nada. Nosso time está pronto para ajudar você a configurar e extrair o máximo da plataforma.</p>
                            </div>
                        </div>
                    </div>
                    <div class="benefits-image">
                        <h3>Pronto para escalar?</h3>
                        <p style="margin-bottom: 20px; font-size: 1.1rem;">Empresas que utilizam o CPXB ERP reduzem em até 60% o tempo gasto em tarefas operacionais.</p>
                        <a href="#planos" class="btn-cta btn-main" style="background: white; color: var(--cpxb-blue);">Começar Agora</a>
                    </div>
                </div>
            </div>
        </section>

        <section id="segmentos" class="section-pad bg-white">
            <div class="container">
                <h2 class="section-title">Feito para o seu negócio</h2>
                <p class="section-subtitle">O CPXB ERP é flexível e atende a dezenas de segmentos. Encontre o seu abaixo:</p>

                <div class="search-wrapper">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M21.53 20.47l-4.7-4.7A7.92 7.92 0 0018 10a8 8 0 10-8 8 7.92 7.92 0 005.77-2.17l4.7 4.7a.75.75 0 001.06-1.06zM4 10a6 6 0 1112 0 6 6 0 01-12 0z"/>
                    </svg>
                    <input type="text" id="search-segmentos" placeholder="Busque por Ex: Adega, Oficina, Loja...">
                </div>

                <div id="lista-segmentos" class="segmentos-grid">
                    <a href="#planos" class="item-segmento" data-name="Adega"><div class="segmento-icon">🍷</div><p>Adega</p></a>
                    <a href="#planos" class="item-segmento" data-name="Agência de Viagens"><div class="segmento-icon">✈️</div><p>Agência de Viagens</p></a>
                    <a href="#planos" class="item-segmento" data-name="Alimentos e Bebidas"><div class="segmento-icon">🍔</div><p>Alimentos e Bebidas</p></a>
                    <a href="#planos" class="item-segmento" data-name="Assistência Técnica"><div class="segmento-icon">🔧</div><p>Assistência Técnica</p></a>
                    <a href="#planos" class="item-segmento" data-name="Autoescola"><div class="segmento-icon">🚦</div><p>Autoescola</p></a>
                    <a href="#planos" class="item-segmento" data-name="Autopeças"><div class="segmento-icon">⚙️</div><p>Autopeças</p></a>
                    <a href="#planos" class="item-segmento" data-name="Banca de Jornal"><div class="segmento-icon">📰</div><p>Banca de Jornal</p></a>
                    <a href="#planos" class="item-segmento" data-name="Barbearia"><div class="segmento-icon">💈</div><p>Barbearia</p></a>
                    <a href="#planos" class="item-segmento" data-name="Beleza e Estética"><div class="segmento-icon">💅</div><p>Beleza e Estética</p></a>
                    <a href="#planos" class="item-segmento" data-name="Bicicletaria"><div class="segmento-icon">🚲</div><p>Bicicletaria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Bijuteria e Joalheria"><div class="segmento-icon">💍</div><p>Bijuteria e Joalheria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Cafeteria"><div class="segmento-icon">☕</div><p>Cafeteria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Consultoria Empresarial"><div class="segmento-icon">💼</div><p>Consultoria Empresarial</p></a>
                    <a href="#planos" class="item-segmento" data-name="Contabilidade"><div class="segmento-icon">📊</div><p>Contabilidade</p></a>
                    <a href="#planos" class="item-segmento" data-name="Despachante"><div class="segmento-icon">📁</div><p>Despachante</p></a>
                    <a href="#planos" class="item-segmento" data-name="Distribuidoras"><div class="segmento-icon">📦</div><p>Distribuidoras</p></a>
                    <a href="#planos" class="item-segmento" data-name="Distribuidora de Bebidas"><div class="segmento-icon">🍻</div><p>Distribuidora de Bebidas</p></a>
                    <a href="#planos" class="item-segmento" data-name="Distribuidora de Gás"><div class="segmento-icon">🛢️</div><p>Distribuidora de Gás</p></a>
                    <a href="#planos" class="item-segmento" data-name="Distribuidora de Produtos de Limpeza"><div class="segmento-icon">🧼</div><p>Distribuidora de Produtos de Limpeza</p></a>
                    <a href="#planos" class="item-segmento" data-name="Empório"><div class="segmento-icon">🧀</div><p>Empório</p></a>
                    <a href="#planos" class="item-segmento" data-name="Empresa de Segurança"><div class="segmento-icon">🛡️</div><p>Empresa de Segurança</p></a>
                    <a href="#planos" class="item-segmento" data-name="Esquadrias de Metais"><div class="segmento-icon">🏗️</div><p>Esquadrias de Metais</p></a>
                    <a href="#planos" class="item-segmento" data-name="Farmácia e Drogaria"><div class="segmento-icon">💊</div><p>Farmácia e Drogaria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Floricultura"><div class="segmento-icon">💐</div><p>Floricultura</p></a>
                    <a href="#planos" class="item-segmento" data-name="Gráficas"><div class="segmento-icon">🖨️</div><p>Gráficas</p></a>
                    <a href="#planos" class="item-segmento" data-name="Hotelaria"><div class="segmento-icon">🏨</div><p>Hotelaria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Igreja"><div class="segmento-icon">⛪</div><p>Igreja</p></a>
                    <a href="#planos" class="item-segmento" data-name="Lanchonete"><div class="segmento-icon">🥪</div><p>Lanchonete</p></a>
                    <a href="#planos" class="item-segmento" data-name="Livraria"><div class="segmento-icon">📚</div><p>Livraria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Lojas"><div class="segmento-icon">🛍️</div><p>Lojas</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Artigos Esportivos"><div class="segmento-icon">⚽</div><p>Loja de Artigos Esportivos</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Artigos Militares"><div class="segmento-icon">👮</div><p>Loja de Artigos Militares</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Brinquedos"><div class="segmento-icon">🧸</div><p>Loja de Brinquedos</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Calçados"><div class="segmento-icon">👞</div><p>Loja de Calçados</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Casa e Decoração"><div class="segmento-icon">🛋️</div><p>Loja de Casa e Decoração</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Celular"><div class="segmento-icon">📱</div><p>Loja de Celular</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Conveniência"><div class="segmento-icon">🏪</div><p>Loja de Conveniência</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Cortinas e Tapetes"><div class="segmento-icon">🧶</div><p>Loja de Cortinas e Tapetes</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Cosméticos"><div class="segmento-icon">💄</div><p>Loja de Cosméticos</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Embalagens"><div class="segmento-icon">🥡</div><p>Loja de Embalagens</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Equipamentos de Segurança"><div class="segmento-icon">🦺</div><p>Loja de Equipamentos de Segurança</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Games"><div class="segmento-icon">🎮</div><p>Loja de Games</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Instrumentos Musicais"><div class="segmento-icon">🎸</div><p>Loja de Instrumentos Musicais</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Jardinagem"><div class="segmento-icon">🌻</div><p>Loja de Jardinagem</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Óculos"><div class="segmento-icon">👓</div><p>Loja de Óculos</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Pesca"><div class="segmento-icon">🎣</div><p>Loja de Pesca</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Roupas"><div class="segmento-icon">👗</div><p>Loja de Roupas</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Som"><div class="segmento-icon">🔊</div><p>Loja de Som</p></a>
                    <a href="#planos" class="item-segmento" data-name="Loja de Tintas"><div class="segmento-icon">🎨</div><p>Loja de Tintas</p></a>
                    <a href="#planos" class="item-segmento" data-name="Materiais de Construção"><div class="segmento-icon">🧱</div><p>Materiais de Construção</p></a>
                    <a href="#planos" class="item-segmento" data-name="MEI"><div class="segmento-icon">🧑‍💼</div><p>MEI</p></a>
                    <a href="#planos" class="item-segmento" data-name="Mercados"><div class="segmento-icon">🛒</div><p>Mercados</p></a>
                    <a href="#planos" class="item-segmento" data-name="Minimercado"><div class="segmento-icon">🧺</div><p>Minimercado</p></a>
                    <a href="#planos" class="item-segmento" data-name="Oficina Mecânica"><div class="segmento-icon">🛠️</div><p>Oficina Mecânica</p></a>
                    <a href="#planos" class="item-segmento" data-name="Panificadora e Confeitaria"><div class="segmento-icon">🥐</div><p>Panificadora e Confeitaria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Papelaria"><div class="segmento-icon">✏️</div><p>Papelaria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Perfumaria"><div class="segmento-icon">🧴</div><p>Perfumaria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Pet Shops"><div class="segmento-icon">🐶</div><p>Pet Shops</p></a>
                    <a href="#planos" class="item-segmento" data-name="Serralheria"><div class="segmento-icon">🏭</div><p>Serralheria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Serviços de Escritório"><div class="segmento-icon">🏢</div><p>Serviços de Escritório</p></a>
                    <a href="#planos" class="item-segmento" data-name="Sorveteria"><div class="segmento-icon">🍦</div><p>Sorveteria</p></a>
                    <a href="#planos" class="item-segmento" data-name="Studio de Pilates"><div class="segmento-icon">🧘‍♀️</div><p>Studio de Pilates</p></a>
                    <a href="#planos" class="item-segmento" data-name="Tecnologia e Informática"><div class="segmento-icon">💻</div><p>Tecnologia e Informática</p></a>
                    <a href="#planos" class="item-segmento" data-name="Transportadora"><div class="segmento-icon">🚚</div><p>Transportadora</p></a>
                </div>

                <button id="loadMore-segmentos" class="btn-load-more">Ver mais segmentos</button>
            </div>
        </section>

        <?php
        // BLOCO DOS PLANOS
        ob_start();
        ?>
        <div class="pricing-grid">
            <div class="plan-card">
                <div class="plan-header">
                    <h3>Starter</h3>
                    <div class="price">R$ 97<span>/mês</span></div>
                    <p style="color: #888; font-size: 0.85rem;">Ideal para microempreendedores</p>
                </div>
                <ul class="plan-features">
                    <li><strong>PDV Balcão:</strong> Vendas rápidas e intuitivas.</li>
                    <li><strong>Controle de Caixa:</strong> Abertura e fechamento blindados.</li>
                    <li><strong>Financeiro Base:</strong> Gestão de Receitas e Despesas.</li>
                    <li><strong>Estoque:</strong> Gestão de saldos e inventário manual.</li>
                    <li><strong>Cadastros:</strong> Clientes, Produtos e Fornecedores ilimitados.</li>
                    <li><strong>Acessos:</strong> Níveis para Atendente e Gerente.</li>
                    <li class="feature-disabled">Emissão Fiscal (NFe, NFCe, NFSe)</li>
                    <li class="feature-disabled">Automação XML (Entrada de Compras)</li>
                    <li class="feature-disabled">Logística Avançada (CTe e MDFe)</li>
                </ul>
                <div class="plan-footer">
                    <a href="<?php echo BASE_URL; ?>/cadastro/nova_empresa.php?plano=1" class="btn-plan btn-starter">Assinar Starter</a>
                </div>
            </div>

            <div class="plan-card">
                <div class="plan-header">
                    <h3>Essencial</h3>
                    <div class="price">R$ 157<span>/mês</span></div>
                    <p style="color: #888; font-size: 0.85rem;">Para empresas em expansão</p>
                </div>
                <ul class="plan-features">
                    <li><strong>Tudo do Plano Starter</strong></li>
                    <li><strong>Faturamento Total:</strong> NFe, NFCe e NFS-e Nacional.</li>
                    <li><strong>Logística e Frete:</strong> Emissão de CTe e MDFe nativa.</li>
                    <li><strong>Automação XML:</strong> Entrada automática via NF-e.</li>
                    <li><strong>Fluxo de Caixa:</strong> BI com projeções.</li>
                    <li><strong>Auditoria:</strong> Logs detalhados do sistema.</li>
                    <li><strong>Certificação:</strong> Assinatura Digital local via A1.</li>
                    <li class="feature-disabled">RH Estratégico: Ponto Digital</li>
                </ul>
                <div class="plan-footer">
                    <a href="<?php echo BASE_URL; ?>/cadastro/nova_empresa.php?plano=3" class="btn-plan btn-essencial">Assinar Essencial</a>
                </div>
            </div>

            <div class="plan-card featured">
                <div class="best-value">Recomendado</div>
                <div class="plan-header">
                    <h3>Premium</h3>
                    <div class="price">R$ 197<span>/mês</span></div>
                    <p style="color: #888; font-size: 0.85rem;">Gestão completa para empresas sérias</p>
                </div>
                <ul class="plan-features">
                    <li><strong>Tudo do Plano Starter</strong></li>
                    <li><strong>Faturamento Total:</strong> NFe, NFCe e NFS-e Nacional.</li>
                    <li><strong>Logística e Frete:</strong> Emissão de CTe e MDFe nativa.</li>
                    <li><strong>Automação XML:</strong> Entrada automática via NF-e.</li>
                    <li><strong>Fluxo de Caixa:</strong> BI com projeções e saldos.</li>
                    <li><strong>Auditoria:</strong> Logs detalhados e precisos.</li>
                    <li><strong>RH Estratégico:</strong> Controle de Ponto Digital.</li>
                    <li><strong>Certificação:</strong> Assinatura Digital local via A1.</li>
                </ul>
                <div class="plan-footer">
                    <a href="<?php echo BASE_URL; ?>/cadastro/nova_empresa.php?plano=2" class="btn-plan btn-premium">Assinar Premium</a>
                </div>
            </div>
        </div>
        <?php
        $planos_html = ob_get_clean();
        ?>

        <section id="planos" class="section-pad">
            <div class="container">
                <h2 class="section-title">Escolha o motor do seu crescimento</h2>
                <p class="section-subtitle">Planos transparentes, sem letrinhas miúdas. Mude de plano a qualquer momento conforme a sua empresa cresce.</p>
                <?php echo $planos_html; ?>
            </div>
        </section>

        <section class="section-pad bg-white">
            <div class="container">
                <h2 class="section-title">Ainda com dúvidas?</h2>
                <p class="section-subtitle">Separamos as perguntas mais frequentes dos nossos novos clientes.</p>
                
                <div class="faq-grid">
                    <div class="faq-item">
                        <h4>O sistema serve para a minha empresa?</h4>
                        <p>Sim! O CPXB ERP atende desde Microempreendedores Individuais (MEI), até ME, EPP e empresas do Simples Nacional ou Lucro Presumido, oferecendo módulos adaptáveis ao comércio e serviços.</p>
                    </div>
                    <div class="faq-item">
                        <h4>Preciso instalar algum aplicativo no meu computador?</h4>
                        <p>Não. O CPXB é 100% em nuvem. Você só precisa de um navegador de internet (como o Google Chrome) e uma conexão com a internet para acessar toda a plataforma.</p>
                    </div>
                    <div class="faq-item">
                        <h4>Posso cancelar minha assinatura a qualquer momento?</h4>
                        <p>Com certeza. Não exigimos contratos de fidelidade de longo prazo (exceto em negociações anuais específicas). Você tem total liberdade sobre o seu uso.</p>
                    </div>
                    <div class="faq-item">
                        <h4>Como funciona a emissão de notas fiscais?</h4>
                        <p>Basta possuir um Certificado Digital A1. Nosso sistema já está homologado com a SEFAZ do Espírito Santo e integrado aos padrões nacionais para que você emita cupons e notas em poucos segundos.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="section-pad" style="border-top: 1px solid #e0e0e0;">
            <div class="container">
                <h2 class="section-title">Dê o primeiro passo agora</h2>
                <p class="section-subtitle">Selecione o plano ideal abaixo e transforme a gestão do seu negócio hoje mesmo.</p>
                <?php echo $planos_html; ?>
            </div>
        </section>
    </main>

    <footer class="main-footer">
        <p><strong>CPXB ERP</strong> - Uma solução robusta da CPXB Soluções</p>
        
        <p style="margin-top: 10px; font-size: 0.85rem;">Vila Velha - Espírito Santo | Todos os direitos reservados © <?php echo date('Y'); ?></p>
        <p style="font-size: 0.75rem; margin-top: 5px; color: var(--cpxb-pink); font-weight: bold; letter-spacing: 1px;">LEMA: TRABALHA E CONFIA</p>
        <p>66.552.302/0001-80</p>
    </footer>

    <script>
    document.addEventListener("DOMContentLoaded", function() {
        
        // Controle do Menu Hambúrguer (Mobile)
        const btnMenu = document.getElementById('btn-mobile-menu');
        const nav = document.getElementById('main-nav');
        
        if (btnMenu) {
            btnMenu.addEventListener('click', function() {
                nav.classList.toggle('active');
                if (nav.classList.contains('active')) {
                    btnMenu.innerHTML = '✕'; // Ícone de fechar
                } else {
                    btnMenu.innerHTML = '☰'; // Ícone hambúrguer
                }
            });
        }
        
        // Fecha o menu mobile ao clicar em um link
        const navLinks = nav.querySelectorAll('a');
        navLinks.forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth <= 768) {
                    nav.classList.remove('active');
                    btnMenu.innerHTML = '☰';
                }
            });
        });

        // Lógica dos Segmentos
        const searchInput = document.getElementById('search-segmentos');
        const listaSegmentos = document.getElementById('lista-segmentos');
        const itens = listaSegmentos.getElementsByClassName('item-segmento');
        const btnLoadMore = document.getElementById('loadMore-segmentos');
        
        const itensPorPagina = 12;
        let itensVisiveis = itensPorPagina;

        function removerAcentos(texto) {
            return texto.normalize("NFD").replace(/[\u0300-\u036f]/g, "");
        }

        function atualizarVisibilidade() {
            let countAtivos = 0;
            
            for (let i = 0; i < itens.length; i++) {
                itens[i].classList.remove('d-none');
                
                if (i >= itensVisiveis && searchInput.value.trim() === "") {
                    itens[i].classList.add('d-none');
                } else if (searchInput.value.trim() === "") {
                    countAtivos++;
                }
            }

            if (itensVisiveis >= itens.length || searchInput.value.trim() !== "") {
                btnLoadMore.style.display = "none";
            } else {
                btnLoadMore.style.display = "block";
            }
        }

        searchInput.addEventListener('input', function() {
            let filter = removerAcentos(searchInput.value.toLowerCase());
            
            for (let i = 0; i < itens.length; i++) {
                let nomeSegmento = removerAcentos(itens[i].getAttribute('data-name').toLowerCase());
                
                if (nomeSegmento.includes(filter)) {
                    itens[i].classList.remove('d-none');
                } else {
                    itens[i].classList.add('d-none');
                }
            }

            if (filter === "") {
                atualizarVisibilidade();
            } else {
                btnLoadMore.style.display = "none";
            }
        });

        if(btnLoadMore) {
            btnLoadMore.addEventListener('click', function() {
                itensVisiveis += itensPorPagina;
                atualizarVisibilidade();
            });
        }

        atualizarVisibilidade();
    });
    </script>
</body>
</html>