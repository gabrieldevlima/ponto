<?php
declare(strict_types=1);
/**
 * Instalação nova: o primeiro administrador só nasce com senha fornecida por
 * quem instala (variável de ambiente ADMIN_INITIAL_PASSWORD).
 *
 * Usa um banco descartável, criado e removido aqui, para exercitar a tabela
 * `admins` vazia sem tocar no banco configurado. Precisa de usuário com
 * permissão de CREATE DATABASE (config.local.php ou root local sem senha).
 *
 * Execução: php tests/test_admin_inicial.php
 */

$raiz = dirname(__DIR__);
foreach (['config.local.php', 'config.db.php'] as $local) {
    if (is_file($raiz . '/' . $local)) require $raiz . '/' . $local;
}

$bancoTemp = 'ponto_t_admin_' . bin2hex(random_bytes(4));
$servidorPdo = new PDO(
    'mysql:host=' . ($servidor ?? '127.0.0.1') . ';charset=utf8mb4',
    $usuario ?? 'root',
    $senha ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$servidorPdo->exec("CREATE DATABASE {$bancoTemp} CHARACTER SET utf8mb4");
$servidorPdo->exec("USE {$bancoTemp}");

$logTemp = tempnam(sys_get_temp_dir(), 'adm');
ini_set('log_errors', '1');
ini_set('error_log', $logTemp);

register_shutdown_function(function () use ($servidorPdo, $bancoTemp, $logTemp) {
    $servidorPdo->exec("DROP DATABASE IF EXISTS {$bancoTemp}");
    @unlink($logTemp);
});

function db(): PDO {
    global $servidorPdo;
    return $servidorPdo;
}

require_once $raiz . '/helpers.php';

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [OK]   {$label}\n"; }
    else     { $fail++; echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

/** Roda ensure_default_admin() com a variável de ambiente dada; devolve tudo o que ela emitiu. */
function instalar(?string $senhaEnv): string {
    global $logTemp;
    putenv($senhaEnv === null ? 'ADMIN_INITIAL_PASSWORD' : "ADMIN_INITIAL_PASSWORD={$senhaEnv}");
    file_put_contents($logTemp, '');
    ob_start();
    ensure_default_admin();
    $saida = (string)ob_get_clean();
    return $saida . (string)file_get_contents($logTemp);
}

function totalAdmins(): int {
    return (int)db()->query('SELECT COUNT(*) FROM admins')->fetchColumn();
}

echo "[1] Tabela vazia, sem senha fornecida\n";
$emitido = instalar(null);
check('nenhuma conta é criada', totalAdmins() === 0, 'contas=' . totalAdmins());
check('avisa como criar o administrador',
      str_contains($emitido, 'ADMIN_INITIAL_PASSWORD') && str_contains($emitido, 'setup_admin.php'));

db()->exec('DELETE FROM admins');
echo "[2] Senha fraca é recusada\n";
$emitido = instalar('12345678');
check('nenhuma conta é criada', totalAdmins() === 0, 'contas=' . totalAdmins());
check('a senha recusada não aparece na saída nem no log', !str_contains($emitido, '12345678'));

db()->exec('DELETE FROM admins');
echo "[3] Senha fornecida por quem instala\n";
$escolhida = 'Trov4o-Vermelho!';
$emitido = instalar($escolhida);
check('uma conta é criada', totalAdmins() === 1, 'contas=' . totalAdmins());
$conta = db()->query('SELECT username, role, password_hash FROM admins LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
check('é o administrador de rede',
      ($conta['username'] ?? '') === 'admin' && ($conta['role'] ?? '') === 'network_admin');
check('a senha fornecida é a que vale', password_verify($escolhida, (string)($conta['password_hash'] ?? '')));
check('a senha não aparece na saída nem no log', !str_contains($emitido, $escolhida));

echo "[4] Tabela já com administrador\n";
$antes = (string)($conta['password_hash'] ?? '');
instalar('Outra-Frase#Longa7');
check('não cria outra conta', totalAdmins() === 1);
check('não troca a senha existente',
      (string)db()->query('SELECT password_hash FROM admins LIMIT 1')->fetchColumn() === $antes);

echo "[5] Instalação por SQL não traz senha pronta\n";
// lhci_seed.sql (só CI) e install_demo.sql (demonstração) ficam de fora de propósito.
foreach (['sql/install/install.sql', 'sql/install/install_production_complete.sql', 'sql/seeds/ci_reference.sql'] as $arquivo) {
    if (!is_file($raiz . '/' . $arquivo)) continue;
    preg_match_all('/INSERT[^;]*?INTO\s+`?admins`?[^;]*;/i', (string)file_get_contents($raiz . '/' . $arquivo), $m);
    $comHash = preg_grep('/\$2[aby]\$\d\d\$/', $m[0]);
    check("{$arquivo} não insere administrador com senha utilizável", $comHash === []);
}

// Sem administrador pronto, bin/setup_admin.php é o caminho: ele grava `name`.
echo "[6] Tabela de uma instalação nova aceita o setup_admin.php\n";
check('tabela criada pelo sistema tem a coluna name',
      (bool)db()->query("SHOW COLUMNS FROM admins LIKE 'name'")->fetch());
foreach (['sql/install/install.sql', 'sql/install/install_production_complete.sql'] as $arquivo) {
    preg_match('/CREATE TABLE IF NOT EXISTS admins \(.*?ENGINE/s', (string)file_get_contents($raiz . '/' . $arquivo), $m);
    check("{$arquivo} cria admins com a coluna name",
          (bool)preg_match('/^\s*name VARCHAR/m', $m[0] ?? ''));
}

echo "[7] Scripts pontuais sem login fora do projeto\n";
$sobras = array_merge(
    glob($raiz . '/public/admin/tools/legacy/*.php') ?: [],
    glob($raiz . '/public/admin/write_*.php') ?: []
);
check('nenhum script pontual publicável', $sobras === [], implode(', ', array_map('basename', $sobras)));

echo "\n=== Resultado ===\n";
echo "Passed: {$pass}\n";
echo "Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
