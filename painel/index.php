<?php
// Painel dos noivos: quem já confirmou presença no casamento. Só leitura, protegido por senha.
//   Usuários de verdade: tabela wp_torti_painel_usuarios (senha com hash), criados pelos próprios noivos
//   no link ./?convite=CÓDIGO. O link para de funcionar ao chegar em MAX_USUARIOS; senha esquecida:
//   apagar a linha do usuário na tabela e criar de novo pelo mesmo link.
//   admin + 123: modo de teste, só com os convidados fictícios abaixo. Nunca consulta o banco,
//   por isso a senha pode ser fraca e ficar no código.
session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']), 'samesite' => 'Lax']);
session_name('painel_casamento');
session_start();

require_once __DIR__ . '/../api/config.php';
header('Content-Type: text/html; charset=utf-8');   // o config.php define JSON
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

const MAX_USUARIOS = 2;
const CONVITE_SHA256 = '2e785efdcf03df25bc71c194abc3f318508a572bc9f4751fe5f2609334fb207d';   // só o hash: o código não fica no repositório

$erro = '';
$texto = fn($campo) => is_string($_POST[$campo] ?? null) ? $_POST[$campo] : '';
$usuario = strtolower(trim($texto('usuario')));
$senha = $texto('senha');

function criar_tabela_usuarios(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS wp_torti_painel_usuarios (
        usuario VARCHAR(30) PRIMARY KEY,
        senha_hash VARCHAR(255) NOT NULL,
        criado_em DATETIME NOT NULL
    )');
}

$convite = is_string($_GET['convite'] ?? null) && hash_equals(CONVITE_SHA256, hash('sha256', $_GET['convite']));
$vagas = 0;
if ($convite) {
    criar_tabela_usuarios($pdo);
    $vagas = MAX_USUARIOS - (int)$pdo->query('SELECT COUNT(*) FROM wp_torti_painel_usuarios')->fetchColumn();
}

// [nome, família, confirmado, data, telefone] (DDD 00 não existe: o link não leva a ninguém)
const CONVIDADOS_TESTE = [
    ['Ana Exemplo', 1, 1, '2026-12-08 10:15:00', '00000000000'],
    ['Bruno Exemplo', 1, 1, '2026-12-08 10:15:00', null],
    ['Clara Exemplo', 1, 0, null, null],
    ['Diego Modelo', 2, 1, '2026-12-09 19:40:00', '00000000000'],
    ['Elisa Modelo', 2, 1, '2026-12-09 19:40:00', null],
    ['Fábio Amostra', 3, 0, null, null],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['sair'])) {
        $_SESSION = [];
        session_destroy();
    } elseif ($convite && $vagas > 0) {
        $existe = $pdo->prepare('SELECT COUNT(*) FROM wp_torti_painel_usuarios WHERE usuario = ?');
        $existe->execute([$usuario]);
        if (!preg_match('/^[a-z0-9._-]{3,30}$/', $usuario)) $erro = 'Usuário: de 3 a 30 letras sem acento, números, ponto ou traço.';
        elseif ($usuario === 'admin' || $existe->fetchColumn()) $erro = 'Esse usuário já existe. Escolha outro.';
        elseif (strlen($senha) < 8) $erro = 'A senha precisa de pelo menos 8 caracteres.';
        elseif ($senha !== $texto('senha2')) $erro = 'As duas senhas não são iguais.';
        else {
            $pdo->prepare('INSERT INTO wp_torti_painel_usuarios (usuario, senha_hash, criado_em) VALUES (?, ?, ?)')
                ->execute([$usuario, password_hash($senha, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
            session_regenerate_id(true);
            $_SESSION = ['painel' => 'real', 'usuario' => $usuario];
        }
    } else {
        $acesso = null;
        if ($usuario === 'admin') {
            if ($senha === '123') $acesso = 'teste';
        } else {
            criar_tabela_usuarios($pdo);
            $st = $pdo->prepare('SELECT senha_hash FROM wp_torti_painel_usuarios WHERE usuario = ?');
            $st->execute([$usuario]);
            $hash = $st->fetchColumn();
            if ($hash && password_verify($senha, $hash)) $acesso = 'real';
        }

        if ($acesso) {
            session_regenerate_id(true);
            $_SESSION = ['painel' => $acesso, 'usuario' => $usuario];
        } else {
            // ponytail: só atrasa cada tentativa; se houver ataque de força bruta, bloquear por IP
            sleep(1);
            $erro = 'Usuário ou senha incorretos.';
        }
    }
    if ($erro === '') {
        header('Location: ./');   // recarregar a página não reenvia o formulário
        exit;
    }
}

$acesso = $_SESSION['painel'] ?? null;
$teste = $acesso === 'teste';
$logado = $teste || $acesso === 'real';
$criando = $convite && $vagas > 0;   // com o link de convite válido, mostra a tela de criar usuário
if ($criando) $logado = false;
$fuso = new DateTimeZone('America/Sao_Paulo');
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// iniciais do primeiro e do último nome, para o avatar
$iniciais = function ($nome) {
    $p = preg_split('/\s+/', trim($nome));
    return mb_strtoupper(mb_substr($p[0], 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
};
$ate = fn($data) => (int)(new DateTime('today', $fuso))->diff(new DateTime($data, $fuso))->format('%r%a');
$dias = $ate('2027-02-20');
$prazo = $ate('2027-01-30');

$familias = [];
$total = $confirmados = 0;
if ($logado) {
    $linhas = $teste
        ? array_map(fn($c) => array_combine(['full_name', 'family_id', 'confirmed', 'confirmed_at', 'phone_number'], $c), CONVIDADOS_TESTE)
        : $pdo->query('SELECT full_name, family_id, confirmed, confirmed_at, phone_number
            FROM wp_torti_guests WHERE invited_cha = 3 ORDER BY family_id, id')->fetchAll();
    foreach ($linhas as $g) {
        $g['ok'] = (int)$g['confirmed'] === 1;
        $total++;
        $confirmados += $g['ok'] ? 1 : 0;
        $familias[$g['family_id']][] = $g;
    }
    // quem confirmou por último aparece primeiro
    $ultima = fn($f) => max(array_map(fn($g) => $g['ok'] ? (string)$g['confirmed_at'] : '', $f));
    uasort($familias, fn($a, $b) => $ultima($b) <=> $ultima($a));

    // Planilha: CSV com ; e BOM, que o Excel em português abre direto em colunas.
    $listas = ['confirmados' => [1], 'faltam' => [0], 'todos' => [0, 1]];
    $qual = $_GET['planilha'] ?? null;
    if (is_string($qual) && isset($listas[$qual])) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="casamento-' . $qual . '-' . ($teste ? 'TESTE-' : '') . date('Y-m-d') . '.csv"');
        $csv = fopen('php://output', 'w');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, ['Nome', 'Família', 'Situação', 'Confirmou em', 'Telefone'], ';', '"', '');
        foreach ($linhas as $g) {
            $ok = (int)$g['confirmed'] === 1;
            if (!in_array((int)$ok, $listas[$qual], true)) continue;
            // formatado como (16) 99999-0000 para o Excel não virar número
            $fone = preg_replace('/^(\d{2})(\d{4,5})(\d{4})$/', '($1) $2-$3', preg_replace('/\D/', '', (string)$g['phone_number']));
            fputcsv($csv, [trim($g['full_name']), $g['family_id'], $ok ? 'Confirmado' : 'Falta confirmar',
                $ok && $g['confirmed_at'] ? date('d/m/Y H:i', strtotime($g['confirmed_at'])) : '', $fone], ';', '"', '');
        }
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0E1E42">
    <title>Painel - Casamento Caio e Looh</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;1,500&family=Jost:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        :root {
            --navy: #14295A; --navy-card: #1D3A75; --navy-deep: #0E1E42;
            --gold: #E4B435; --gold-light: #F0CF7A; --gold-line: rgba(228, 180, 53, 0.35); --gold-tint: rgba(228, 180, 53, 0.13);
            --text: #F6F1E4; --text-light: #C3CEE2;
            --serif: 'Cormorant Garamond', Georgia, serif; --sans: 'Jost', system-ui, sans-serif;
            --suave: cubic-bezier(0.22, 1, 0.36, 1);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        [hidden] { display: none !important; }
        @view-transition { navigation: auto; }   /* transição suave entre login e painel */
        body { font-family: var(--sans); font-size: 1rem; line-height: 1.5; color: var(--text); background: var(--navy); min-height: 100vh; min-height: 100dvh; -webkit-font-smoothing: antialiased; }
        button, input, summary { font: inherit; color: inherit; }
        button, summary { cursor: pointer; }
        a { color: inherit; }
        svg { display: block; }
        :focus-visible { outline: 2px solid var(--gold-light); outline-offset: 3px; }
        h1 { font-family: var(--serif); font-weight: 500; font-style: italic; line-height: 1.05; color: var(--gold); text-wrap: balance; }

        /* ── login ── */
        .login { min-height: 100vh; min-height: 100dvh; display: grid; place-items: end center; padding: 1.25rem; position: relative; overflow: hidden; }
        .foto { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; animation: aproximar 14s ease-out both; }
        .login-foto { position: absolute; inset: 0 0 auto; height: 54vh; overflow: hidden; }   /* só a parte de cima: o cartão não cobre o casal */
        .login-foto .foto { object-position: 50% 52%; }
        .login-foto::after { content: ''; position: absolute; inset: 0; background: linear-gradient(rgba(14, 30, 66, 0.1) 45%, var(--navy)); }
        .cartao { position: relative; z-index: 1; width: min(100%, 25rem); margin-bottom: min(6vh, 3rem); padding: 1.75rem 1.5rem 1.5rem; text-align: center; background: rgba(14, 30, 66, 0.88); backdrop-filter: blur(14px); border: 1px solid var(--gold-line); border-radius: 22px; box-shadow: 0 24px 60px rgba(5, 12, 30, 0.55); animation: subir 0.9s var(--suave) both; }
        .cartao img { height: 52px; width: auto; margin-bottom: 0.6rem; }
        .cartao h1 { font-size: 2.5rem; }
        .cartao p { color: var(--text-light); margin: 0.35rem 0 1.1rem; }
        .cartao label { display: block; text-align: left; font-size: 0.9rem; font-weight: 500; margin: 0.8rem 0 0.3rem; }
        .campo { width: 100%; height: 50px; padding: 0 1rem; font-size: 1.05rem; background: #fff; color: var(--navy); border: 2px solid transparent; border-radius: 12px; outline: none; transition: border-color 0.25s, box-shadow 0.25s; }
        .campo:focus { border-color: var(--gold); box-shadow: 0 0 0 4px rgba(228, 180, 53, 0.3); }
        .campo::placeholder { color: #5E6D88; }
        .botao { width: 100%; height: 50px; margin-top: 1.3rem; border: none; border-radius: 12px; background: var(--gold); color: var(--navy-deep); font-size: 1.05rem; font-weight: 600; transition: background 0.25s, transform 0.25s var(--suave); }
        .botao:hover { background: var(--gold-light); transform: translateY(-2px); }
        .botao:active { transform: scale(0.98); }
        .cartao .erro { color: #FFC9C2; margin: 0.9rem 0 0; animation: tremer 0.4s; }

        /* ── capa ── */
        .capa { position: relative; z-index: 5; min-height: clamp(19rem, 46vh, 26rem); display: flex; flex-direction: column; justify-content: space-between; padding: 1rem clamp(1rem, 4vw, 2.5rem) 2.25rem; }
        .capa-foto { position: absolute; inset: 0; overflow: hidden; z-index: -1; background: var(--navy-deep); }
        .capa-foto .foto { object-position: 50% 48%; }
        .capa-foto::after { content: ''; position: absolute; inset: 0; background: linear-gradient(rgba(14, 30, 66, 0.55), rgba(14, 30, 66, 0.25) 35%, rgba(20, 41, 90, 0.88) 78%, var(--navy)); }
        .topo { position: relative; display: flex; align-items: center; gap: 0.6rem; }
        .topo img { height: 42px; width: auto; margin-right: auto; filter: drop-shadow(0 2px 8px rgba(5, 12, 30, 0.6)); }
        .acao { display: flex; align-items: center; gap: 0.45rem; height: 44px; padding: 0 1rem; border: 1px solid var(--gold-line); border-radius: 999px; background: rgba(14, 30, 66, 0.88); color: var(--text); font-size: 0.95rem; font-weight: 500; list-style: none; text-decoration: none; transition: border-color 0.25s, background 0.25s, color 0.25s; }
        .acao::-webkit-details-marker { display: none; }
        .acao svg { width: 18px; height: 18px; color: var(--gold); transition: color 0.25s; }
        .acao:hover, details[open] > .acao { background: var(--gold); border-color: var(--gold); color: var(--navy-deep); }
        .acao:hover svg, details[open] > .acao svg { color: var(--navy-deep); }
        .menu { position: absolute; right: 0; top: calc(100% + 0.5rem); width: 15.5rem; padding: 0.4rem; background: var(--navy-deep); border: 1px solid var(--gold-line); border-radius: 16px; box-shadow: 0 18px 45px rgba(5, 12, 30, 0.6); animation: descer 0.3s var(--suave); }
        .menu a { display: flex; justify-content: space-between; padding: 0.7rem 0.85rem; border-radius: 11px; text-decoration: none; transition: background 0.2s; }
        .menu a:hover, .menu a:focus-visible { background: var(--navy-card); }
        .menu b { color: var(--gold); font-weight: 600; }
        .capa-texto { max-width: calc(72rem - 2 * clamp(1rem, 4vw, 2.5rem)); width: 100%; margin: 0 auto; text-shadow: 0 2px 18px rgba(5, 12, 30, 0.7); animation: subir 0.9s var(--suave) both; }
        .capa-texto h1 { font-size: clamp(3rem, 11vw, 5rem); }
        .capa-texto p { font-size: 1.1rem; margin-top: 0.4rem; }

        /* ── conteúdo ── */
        .conteudo { max-width: 72rem; margin: 0 auto; padding: 0 clamp(1rem, 4vw, 2.5rem) 4rem; }
        .teste { display: inline-block; margin-bottom: 0.7rem; padding: 0.2rem 0.8rem; border: 1px dashed var(--gold); border-radius: 999px; background: rgba(14, 30, 66, 0.88); color: var(--gold-light); font-size: 0.85rem; text-shadow: none; }
        .resumo { display: grid; grid-template-columns: auto 1fr; align-items: center; gap: clamp(1.1rem, 5vw, 3rem); padding: clamp(1.1rem, 4vw, 2rem); background: var(--navy-card); border: 1px solid var(--gold-line); border-radius: 24px; box-shadow: 0 14px 40px rgba(5, 12, 30, 0.4); animation: subir 0.9s 0.12s var(--suave) both; }
        .anel { position: relative; width: clamp(8rem, 33vw, 11.5rem); aspect-ratio: 1; display: grid; place-items: center; }
        .anel svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
        .anel circle { fill: none; stroke-width: 9; stroke: rgba(228, 180, 53, 0.16); }
        .anel .cheio { stroke: var(--gold); stroke-linecap: round; stroke-dasharray: 100; stroke-dashoffset: calc(100 - var(--pct)); animation: encher 1.5s 0.3s var(--suave) both; }
        .num { font-family: var(--serif); font-weight: 600; line-height: 1; color: var(--gold); font-variant-numeric: lining-nums tabular-nums; }
        .anel div { text-align: center; }
        .anel .num { font-size: clamp(2.3rem, 10vw, 3.4rem); }
        .anel small { display: block; color: var(--text-light); font-size: 0.85rem; }
        .numeros { display: grid; gap: 0.7rem; }
        .numeros p { display: flex; align-items: baseline; gap: 0.6rem; }
        .numeros .num { font-size: clamp(1.9rem, 7vw, 2.7rem); min-width: 1.6em; text-align: right; }
        .prazo { color: var(--text-light); font-size: 0.95rem; text-align: center; margin: 1rem 0 0; }
        .novas { display: block; width: fit-content; margin: 1.1rem auto 0; padding: 0.5rem 1.2rem; border-radius: 999px; background: var(--gold); color: var(--navy-deep); font-weight: 600; animation: surgir 0.7s 0.6s var(--suave) both; }

        .barra { position: sticky; top: 0; z-index: 4; display: grid; gap: 0.7rem; padding: 1rem 0; margin-top: 0.75rem; background: var(--navy); box-shadow: 0 14px 14px -10px var(--navy); }
        .filtros { position: relative; display: grid; grid-template-columns: repeat(3, 1fr); padding: 4px; background: var(--navy-deep); border-radius: 14px; }
        .filtros::before { content: ''; position: absolute; top: 4px; bottom: 4px; left: 4px; width: calc((100% - 8px) / 3); border-radius: 10px; background: var(--gold); transform: translateX(calc(var(--pos) * 100%)); transition: transform 0.45s var(--suave); }
        .filtros button { position: relative; height: 42px; border: none; border-radius: 10px; background: none; color: var(--text); font-size: 0.95rem; font-weight: 500; transition: color 0.3s; }
        .filtros button[aria-pressed="true"] { color: var(--navy-deep); font-weight: 600; }

        .lista { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr)); align-items: start; gap: 0.9rem; padding-top: 0.4rem; }
        .familia { background: var(--navy-card); border: 1px solid var(--gold-line); border-radius: 20px; padding: 0.9rem 1.1rem 0.5rem; transition: border-color 0.3s, transform 0.4s var(--suave), box-shadow 0.4s; animation: surgir 0.6s var(--suave) backwards; animation-delay: calc(min(var(--i, 0), 14) * 45ms); }
        .familia header { display: flex; align-items: center; gap: 0.6rem; color: var(--text-light); font-size: 0.88rem; padding-bottom: 0.35rem; }
        .familia header i { flex: 1; height: 4px; border-radius: 4px; background: rgba(228, 180, 53, 0.16); overflow: hidden; }
        .familia header i::after { content: ''; display: block; height: 100%; width: var(--pct); border-radius: 4px; background: var(--gold); }
        .pessoa { display: flex; align-items: center; gap: 0.8rem; padding: 0.6rem 0; }
        .avatar { position: relative; width: 44px; height: 44px; flex: none; display: grid; place-items: center; border-radius: 50%; border: 1px solid var(--gold-line); color: var(--text-light); font-family: var(--serif); font-size: 1.15rem; font-weight: 600; }
        .ok .avatar { background: var(--gold); border-color: var(--gold); color: var(--navy-deep); }
        .nome { flex: 1; min-width: 0; font-size: 1.05rem; font-weight: 500; line-height: 1.3; overflow-wrap: anywhere; }
        .nome small { display: block; font-size: 0.86rem; font-weight: 400; color: var(--text-light); }
        .nova small::before { content: 'Nova · '; color: var(--gold-light); font-weight: 600; }
        .zap { width: 44px; height: 44px; flex: none; display: grid; place-items: center; border-radius: 50%; color: var(--gold); transition: background 0.25s, color 0.25s; }
        .zap:hover { background: var(--gold); color: var(--navy-deep); }
        .zap svg { width: 22px; height: 22px; }
        .vazio { text-align: center; color: var(--text-light); padding: 3rem 1rem; }
        .vazio b { display: block; font: italic 500 1.9rem var(--serif); color: var(--gold); margin-bottom: 0.3rem; }

        @media (max-width: 359px) { .resumo { grid-template-columns: 1fr; justify-items: center; } }
        @media (min-width: 760px) {
            .login { place-items: center end; padding-right: max(1.25rem, calc(21vw - 12.5rem)); }
            .login-foto { inset: 0 42% 0 0; height: 100%; }
            .login-foto .foto { object-position: 50% 45%; }
            .login-foto::after { background: linear-gradient(90deg, rgba(14, 30, 66, 0.05) 60%, var(--navy)); }
            .cartao { margin-bottom: 0; }
            .capa-foto .foto { object-position: 50% 38%; }
            .numeros { grid-template-columns: repeat(3, 1fr); }
            .numeros p { flex-direction: column; gap: 0.2rem; }
            .numeros .num { font-size: 3.6rem; text-align: left; min-width: 0; }
            .barra { grid-template-columns: 1fr 26rem; align-items: center; }
        }
        @media (hover: hover) { .familia:hover { transform: translateY(-3px); border-color: var(--gold); box-shadow: 0 14px 32px rgba(5, 12, 30, 0.45); } }

        @keyframes aproximar { from { transform: scale(1.1); } }
        @keyframes subir { from { opacity: 0; transform: translateY(26px); } }
        @keyframes surgir { from { opacity: 0; transform: translateY(16px) scale(0.98); } }
        @keyframes descer { from { opacity: 0; transform: translateY(-8px); } }
        @keyframes encher { from { stroke-dashoffset: 100; } }
        @keyframes tremer { 25% { transform: translateX(-6px); } 60% { transform: translateX(5px); } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } }
    </style>
</head>
<body>

<?php if (!$logado): ?>
<main class="login">
    <div class="login-foto"><img src="../img/casal-capela.jpg" alt="" class="foto"></div>
    <form method="post" class="cartao">
        <img src="../img/logo-cl.png" alt="CL">
        <h1>Caio e Looh</h1>
        <p><?= $criando ? 'Crie o seu usuário para ver os convidados' : 'Acompanhe quem vai celebrar com vocês' ?></p>
        <label for="usuario">Usuário</label>
        <input type="text" id="usuario" name="usuario" class="campo" autocomplete="username" autocapitalize="none" required value="<?= $e($usuario) ?>">
        <label for="senha">Senha</label>
        <input type="password" id="senha" name="senha" class="campo" autocomplete="<?= $criando ? 'new-password' : 'current-password' ?>" required>
        <?php if ($criando): ?>
        <label for="senha2">Repita a senha</label>
        <input type="password" id="senha2" name="senha2" class="campo" autocomplete="new-password" required>
        <?php endif; ?>
        <button class="botao"><?= $criando ? 'Criar usuário' : 'Entrar' ?></button>
        <?php if ($erro): ?><p class="erro" role="alert"><?= $e($erro) ?></p><?php endif; ?>
    </form>
</main>

<?php else: ?>
<div class="capa">
    <div class="capa-foto"><img src="../img/casal-capela.jpg" alt="" class="foto"></div>
    <nav class="topo">
        <img src="../img/logo-cl.png" alt="CL">
        <?php if ($total): ?>
        <details class="exportar">
            <summary class="acao"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>Exportar</summary>
            <div class="menu">
                <a href="?planilha=confirmados" download>Confirmados <b><?= $confirmados ?></b></a>
                <a href="?planilha=faltam" download>Faltam confirmar <b><?= $total - $confirmados ?></b></a>
                <a href="?planilha=todos" download>Todos os convidados <b><?= $total ?></b></a>
            </div>
        </details>
        <?php endif; ?>
        <form method="post"><button class="acao" name="sair" value="1"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>Sair</button></form>
    </nav>
    <div class="capa-texto">
        <?php if ($teste): ?><span class="teste">Modo de teste: convidados fictícios</span><?php endif; ?>
        <h1>Olá, <?= $e(ucfirst($_SESSION['usuario'] ?? 'noivos')) ?></h1>
        <?php if ($dias > 0): ?><p><?= $dias === 1 ? 'É amanhã o nosso casamento!' : "Faltam $dias dias para o nosso casamento" ?></p>
        <?php elseif ($dias === 0): ?><p>É hoje!</p><?php endif; ?>
    </div>
</div>

<main class="conteudo">
    <?php if ($total === 0): ?>
    <p class="vazio"><b>A lista está a caminho</b>Os convidados do casamento ainda não foram cadastrados no banco.</p>
    <?php else: $pct = $confirmados / $total * 100; ?>
    <section class="resumo" aria-label="Resumo">
        <div class="anel" style="--pct: <?= round($pct, 1) ?>">
            <svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="54"/><?php if ($confirmados): ?><circle class="cheio" cx="60" cy="60" r="54" pathLength="100"/><?php endif; ?></svg>
            <div><span class="num"><span data-contar><?= round($pct) ?></span>%</span><small>confirmados</small></div>
        </div>
        <div class="numeros">
            <p><span class="num" data-contar><?= $confirmados ?></span> <?= $confirmados === 1 ? 'confirmado' : 'confirmados' ?></p>
            <p><span class="num" data-contar><?= $total - $confirmados ?></span> ainda faltam</p>
            <p><span class="num" data-contar><?= $total ?></span> convidados</p>
        </div>
    </section>
    <p class="novas" id="novas" role="status" hidden></p>
    <?php if ($prazo >= 0): ?><p class="prazo"><?= $prazo === 0 ? 'Hoje é o último dia para confirmar' : 'O prazo para confirmar termina em ' . ($prazo === 1 ? '1 dia' : "$prazo dias") . ' (30/01)' ?></p><?php endif; ?>

    <div class="barra">
        <input type="search" id="busca" class="campo" placeholder="Buscar por nome" aria-label="Buscar por nome">
        <div class="filtros" style="--pos: <?= $confirmados ? 0 : 2 ?>">
            <button type="button" data-filtro="1" aria-pressed="<?= $confirmados ? 'true' : 'false' ?>">Confirmados</button>
            <button type="button" data-filtro="0" aria-pressed="false">Faltam</button>
            <button type="button" data-filtro="" aria-pressed="<?= $confirmados ? 'false' : 'true' ?>">Todos</button>
        </div>
    </div>

    <div class="lista">
    <?php foreach ($familias as $familia): $n = count(array_filter($familia, fn($g) => $g['ok'])); ?>
        <section class="familia">
            <header style="--pct: <?= round($n / count($familia) * 100) ?>%"><span><?= $n ?> de <?= count($familia) ?> <?= $n === 1 ? 'confirmado' : 'confirmados' ?></span><i></i></header>
            <?php foreach ($familia as $g): $fone = preg_replace('/\D/', '', (string)$g['phone_number']); ?>
            <div class="pessoa<?= $g['ok'] ? ' ok' : '' ?>" data-ok="<?= $g['ok'] ? 1 : 0 ?>" data-nome="<?= $e($g['full_name']) ?>" data-em="<?= $g['ok'] ? $e($g['confirmed_at']) : '' ?>">
                <span class="avatar" aria-hidden="true"><?= $e($iniciais($g['full_name'])) ?></span>
                <span class="nome"><?= $e(trim($g['full_name'])) ?>
                    <small><?= !$g['ok'] ? 'Ainda não confirmou' : ($g['confirmed_at'] ? 'Confirmou em ' . date('d/m \à\s H:i', strtotime($g['confirmed_at'])) : 'Confirmado') ?></small></span>
                <?php if ($g['ok'] && strlen($fone) >= 10): ?><a class="zap" href="https://wa.me/55<?= $fone ?>" target="_blank" rel="noopener" aria-label="Conversar com <?= $e(trim($g['full_name'])) ?> no WhatsApp" title="WhatsApp"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg></a><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    </div>
    <p class="vazio" id="vazio" hidden><b>Ninguém por aqui</b>Tente outro nome ou outro filtro.</p>
    <?php endif; ?>
</main>

<script>
const $$ = s => [...document.querySelectorAll(s)];

// menu Exportar fecha ao clicar fora ou escolher uma opção
document.addEventListener('click', e => $$('.exportar[open]').forEach(d => {
    if (!d.contains(e.target) || e.target.closest('.menu a')) d.open = false;
}));

const busca = document.getElementById('busca');
if (busca) {
    // busca sem acento e filtro por situação; família sem ninguém visível some
    const semAcento = s => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const botoes = $$('[data-filtro]');
    function aplicar() {
        const filtro = botoes.find(b => b.ariaPressed === 'true').dataset.filtro, termo = semAcento(busca.value.trim());
        let i = 0;
        $$('.familia').forEach(f => {
            const pessoas = [...f.querySelectorAll('.pessoa')];
            pessoas.forEach(p => p.hidden = (filtro !== '' && p.dataset.ok !== filtro) || !semAcento(p.dataset.nome).includes(termo));
            f.hidden = pessoas.every(p => p.hidden);
            if (!f.hidden) f.style.setProperty('--i', i++);   // entrada em cascata
        });
        document.getElementById('vazio').hidden = i > 0;
    }
    busca.addEventListener('input', aplicar);
    botoes.forEach((b, pos) => b.addEventListener('click', () => {
        botoes.forEach(x => x.setAttribute('aria-pressed', x === b));
        b.parentElement.style.setProperty('--pos', pos);
        aplicar();
    }));
    aplicar();

    // destaca quem confirmou desde a última visita neste aparelho
    try {
        const chave = 'painel-visto<?= $teste ? '-teste' : '' ?>', visto = localStorage.getItem(chave);
        const novas = visto === null ? [] : $$('.pessoa').filter(p => p.dataset.em > visto);
        novas.forEach(p => p.classList.add('nova'));
        if (novas.length) {
            const aviso = document.getElementById('novas');
            aviso.textContent = (novas.length === 1 ? '1 nova confirmação' : novas.length + ' novas confirmações') + ' desde a sua última visita';
            aviso.hidden = false;
        }
        localStorage.setItem(chave, $$('.pessoa').reduce((m, p) => p.dataset.em > m ? p.dataset.em : m, ''));
    } catch {}

    // números contam de 0 até o valor
    if (!matchMedia('(prefers-reduced-motion: reduce)').matches) $$('[data-contar]').forEach(n => {
        const fim = +n.textContent, t0 = performance.now();
        (function passo(t) {
            const x = Math.min(1, Math.max(0, (t - t0) / 1300));
            n.textContent = Math.round(fim * (1 - (1 - x) ** 4));
            if (x < 1) requestAnimationFrame(passo);
        })(t0);
    });
}
</script>
<?php endif; ?>
</body>
</html>
