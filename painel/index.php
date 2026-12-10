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
            $_SESSION['painel'] = 'real';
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
            $_SESSION['painel'] = $acesso;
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
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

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

    // Planilha dos confirmados: CSV com ; e BOM, que o Excel em português abre direto em colunas.
    if (isset($_GET['planilha'])) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="confirmados-casamento-' . ($teste ? 'TESTE-' : '') . date('Y-m-d') . '.csv"');
        $csv = fopen('php://output', 'w');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, ['Nome', 'Família', 'Confirmou em', 'Telefone'], ';', '"', '');
        foreach ($linhas as $g) {
            if ((int)$g['confirmed'] !== 1) continue;
            // formatado como (16) 99999-0000 para o Excel não virar número
            $fone = preg_replace('/^(\d{2})(\d{4,5})(\d{4})$/', '($1) $2-$3', preg_replace('/\D/', '', (string)$g['phone_number']));
            fputcsv($csv, [trim($g['full_name']), $g['family_id'],
                $g['confirmed_at'] ? date('d/m/Y H:i', strtotime($g['confirmed_at'])) : '', $fone], ';', '"', '');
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
    <title>Painel - Casamento Caio e Looh</title>
    <link rel="stylesheet" href="../css/style.css?v=12">
    <style>
        [hidden] { display: none !important; }
        .pn { max-width: 640px; margin: 0 auto; padding: 2rem 1rem 3rem; }
        .pn-logo { height: 56px; width: auto; display: block; margin: 0 auto 0.75rem; }
        .pn-erro { color: #FFC9C2; font-size: 0.85rem; margin-top: 0.75rem; text-align: center; }
        .pn-teste { margin-top: 0.75rem; padding: 0.6rem 1rem; border: 1px dashed var(--gold); border-radius: 8px; color: var(--gold-light); font-size: 0.82rem; text-align: center; }
        .pn .countdown { margin: 1.5rem auto; }
        .pn .countdown-item { flex: 1; }
        .pn-filtros { display: flex; gap: 0.5rem; margin: 0.75rem 0 1.25rem; }
        .pn-filtros button { flex: 1; padding: 0.65rem 0.25rem; border: 1px solid var(--gold-line); border-radius: 8px; background: var(--navy-card); color: var(--text); font: 600 0.78rem var(--font-sans); cursor: pointer; }
        .pn-filtros button[aria-pressed="true"] { background: var(--gold); border-color: var(--gold); color: var(--navy-deep); }
        .pn-filtros button:focus-visible { outline: 2px solid var(--gold-light); outline-offset: 2px; }
        .pn-familia { background: var(--navy-card); border: 1px solid var(--gold-line); border-radius: var(--radius); padding: 0.4rem 1rem; margin-bottom: 0.75rem; }
        .pn-pessoa { display: flex; align-items: center; gap: 0.75rem; padding: 0.6rem 0; }
        .pn-pessoa + .pn-pessoa { border-top: 1px solid rgba(228, 180, 53, 0.15); }
        .pn-sinal { width: 24px; height: 24px; min-width: 24px; border-radius: 50%; border: 2px solid var(--text-muted); display: grid; place-items: center; font-size: 13px; font-weight: 700; }
        .pn-sinal.ok { background: var(--gold); border-color: var(--gold); color: var(--navy-deep); }
        .pn-nome { flex: 1; font-size: 0.95rem; line-height: 1.35; overflow-wrap: anywhere; }
        .pn-nome small { display: block; font-size: 0.75rem; color: var(--text-light); }
        .pn-fone { color: var(--gold-light); font-size: 0.8rem; white-space: nowrap; }
        .pn-planilha { display: block; width: fit-content; margin: 1.75rem auto 0; padding: 0.75rem 1.5rem; border-radius: 8px; background: var(--gold); color: var(--navy-deep); font-size: 0.9rem; font-weight: 600; text-decoration: none; }
        .pn-planilha:hover { background: var(--gold-light); }
        .pn-sair { display: block; margin: 2rem auto 0; background: none; border: none; color: var(--text-light); font: 0.8rem var(--font-sans); text-decoration: underline; cursor: pointer; padding: 0.5rem; }
    </style>
</head>
<body>
<main class="pn">
    <img src="../img/logo-cl.png" alt="CL" class="pn-logo">
    <h1 class="section-title">Confirmações</h1>

<?php if (!$logado): ?>
    <p class="section-subtitle"><?= $criando ? 'Crie o seu usuário para ver os convidados' : 'Área dos noivos' ?></p>
    <form method="post" class="rsvp-container">
        <label class="rsvp-phone-label" for="usuario">Usuário</label>
        <input type="text" id="usuario" name="usuario" class="rsvp-input" autocomplete="username" autocapitalize="none" required autofocus value="<?= $e($usuario) ?>">
        <label class="rsvp-phone-label" for="senha">Senha</label>
        <input type="password" id="senha" name="senha" class="rsvp-input" autocomplete="<?= $criando ? 'new-password' : 'current-password' ?>" required>
        <?php if ($criando): ?>
        <label class="rsvp-phone-label" for="senha2">Repita a senha</label>
        <input type="password" id="senha2" name="senha2" class="rsvp-input" autocomplete="new-password" required>
        <?php endif; ?>
        <button class="rsvp-btn rsvp-btn-primary"><?= $criando ? 'Criar usuário' : 'Entrar' ?></button>
        <?php if ($erro): ?><p class="pn-erro" role="alert"><?= $e($erro) ?></p><?php endif; ?>
    </form>

<?php else: ?>
    <?php if ($teste): ?><p class="pn-teste">Modo de teste: estes convidados são fictícios</p><?php endif; ?>
    <div class="countdown">
        <div class="countdown-item"><span class="countdown-number"><?= $confirmados ?></span><span class="countdown-label">Confirmados</span></div>
        <div class="countdown-item"><span class="countdown-number"><?= $total - $confirmados ?></span><span class="countdown-label">Faltam</span></div>
        <div class="countdown-item"><span class="countdown-number"><?= $total ?></span><span class="countdown-label">Convidados</span></div>
    </div>

    <?php if ($total === 0): ?>
        <p class="rsvp-msg">A lista de convidados do casamento ainda não foi cadastrada no banco.</p>
    <?php else: ?>
    <input type="search" id="busca" class="rsvp-input" placeholder="Buscar por nome" aria-label="Buscar por nome">
    <div class="pn-filtros">
        <button type="button" data-filtro="1" aria-pressed="true">Confirmados</button>
        <button type="button" data-filtro="0" aria-pressed="false">Faltam</button>
        <button type="button" data-filtro="" aria-pressed="false">Todos</button>
    </div>

    <?php foreach ($familias as $familia): ?>
    <section class="pn-familia">
        <?php foreach ($familia as $g): $fone = preg_replace('/\D/', '', (string)$g['phone_number']); ?>
        <div class="pn-pessoa" data-ok="<?= $g['ok'] ? 1 : 0 ?>" data-nome="<?= $e($g['full_name']) ?>">
            <span class="pn-sinal<?= $g['ok'] ? ' ok' : '' ?>" aria-hidden="true"><?= $g['ok'] ? '&#10003;' : '' ?></span>
            <span class="pn-nome"><?= $e(trim($g['full_name'])) ?>
                <small><?= !$g['ok'] ? 'Ainda não confirmou' : ($g['confirmed_at'] ? 'Confirmou em ' . date('d/m \à\s H:i', strtotime($g['confirmed_at'])) : 'Confirmado') ?></small></span>
            <?php if ($g['ok'] && strlen($fone) >= 10): ?><a class="pn-fone" href="https://wa.me/55<?= $fone ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endforeach; ?>
    <p class="rsvp-msg" id="vazio" hidden>Ninguém nesta lista.</p>
    <?php endif; ?>

    <?php if ($confirmados): ?><a class="pn-planilha" href="?planilha=1">Baixar planilha dos confirmados</a><?php endif; ?>
    <form method="post"><button class="pn-sair" name="sair" value="1">Sair</button></form>

    <script>
    // busca sem acento e filtro por situação; família sem ninguém visível some
    const semAcento = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    const busca = document.getElementById('busca');
    const botoes = document.querySelectorAll('[data-filtro]');
    let filtro = '1';
    function aplicar() {
        const termo = semAcento(busca.value.trim());
        let visiveis = 0;
        document.querySelectorAll('.pn-familia').forEach(f => {
            let n = 0;
            f.querySelectorAll('.pn-pessoa').forEach(p => {
                p.hidden = (filtro !== '' && p.dataset.ok !== filtro) || !semAcento(p.dataset.nome).includes(termo);
                if (!p.hidden) n++;
            });
            f.hidden = n === 0;
            visiveis += n;
        });
        document.getElementById('vazio').hidden = visiveis > 0;
    }
    if (busca) {
        busca.addEventListener('input', aplicar);
        botoes.forEach(b => b.addEventListener('click', () => {
            filtro = b.dataset.filtro;
            botoes.forEach(x => x.setAttribute('aria-pressed', x === b));
            aplicar();
        }));
        aplicar();
    }
    </script>
<?php endif; ?>
</main>
</body>
</html>
