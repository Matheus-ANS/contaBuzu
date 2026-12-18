<?php
@ini_set('display_errors', '1');
@ini_set('display_startup_errors', '1');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'db.php';

$usuarioId = (int)$_SESSION['usuario_id'];
$loggedNome = $_SESSION['usuario_nome'] ?? 'Usuário';
$loggedCargo = $_SESSION['usuario_cargo'] ?? '';
$loggedAcesso = (int)($_SESSION['usuario_acesso'] ?? 0);

try {
    $stmtUser = $pdo->prepare("SELECT idusuarios, nome, login, acesso, cargo, ativo FROM cb_usuarios WHERE idusuarios = ? LIMIT 1");
    $stmtUser->execute([$usuarioId]);
    $userRow = $stmtUser->fetch();
    if (!$userRow || (isset($userRow['ativo']) && (int)$userRow['ativo'] === 0)) {
        session_unset();
        session_destroy();
        header('Location: login.php');
        exit;
    }
    $loggedAcesso = (int)$userRow['acesso'];
    $loggedCargo = $userRow['cargo'] ?? '';
    $loggedNome = $userRow['nome'] ?? $userRow['login'];
} catch (\Exception $e) {}

$isAdmin = ($loggedAcesso === 1) || (strcasecmp($loggedCargo, 'administrador') === 0) || (strcasecmp($loggedCargo, 'admin') === 0);
$isGerente = ($loggedAcesso === 2) || (strcasecmp($loggedCargo, 'coordenador') === 0) || (strcasecmp($loggedCargo, 'gerente') === 0);

if (!$isAdmin && !$isGerente) {
    header('Location: index.php');
    exit;
}

$mensagemSucesso = '';
$mensagemErro = '';

// Processamento de encerramento de pesquisa
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'finalizar_pesquisa_gerente') {
        $idPesq = (int)($_POST['idPesquisa'] ?? 0);
        if ($idPesq > 0) {
            $stmtP = $pdo->prepare("SELECT idGerente, nome FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
            $stmtP->execute([$idPesq]);
            $pData = $stmtP->fetch();

            if (!$isAdmin && (!$pData || (int)$pData['idGerente'] !== $usuarioId)) {
                $mensagemErro = "Permissão negada para finalizar esta pesquisa.";
            } else {
                $pdo->prepare("UPDATE cb_pesquisa SET status = 'concluida', dataFim = NOW() WHERE idPesquisa = ?")->execute([$idPesq]);
                $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idPesquisa = ? AND status = 'ativa'")->execute([$idPesq]);
                $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idPesquisa = ?")->execute([$idPesq]);
                $mensagemSucesso = "Pesquisa finalizada com sucesso!";
            }
        }
    }
}

// Carregar pesquisas
$pesquisas = [];
try {
    $sqlP = "
        SELECT p.*, COALESCE(u.nome, u.login, 'Gerente') as gerenteNome
        FROM cb_pesquisa p
        LEFT JOIN cb_usuarios u ON p.idGerente = u.idusuarios
        WHERE LOWER(COALESCE(p.status, '')) != 'cancelada'
    ";
    $paramsP = [];
    if ($isGerente && !$isAdmin) {
        $sqlP .= " AND p.idGerente = ? ";
        $paramsP[] = $usuarioId;
    }
    $sqlP .= " ORDER BY p.idPesquisa DESC ";
    $stmtP = $pdo->prepare($sqlP);
    $stmtP->execute($paramsP);
    $pesquisas = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pesquisas as &$pesq) {
        $pId = (int)$pesq['idPesquisa'];
        // Linhas
        $stmtL = $pdo->prepare("SELECT l.numero FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ?");
        $stmtL->execute([$pId]);
        $pesq['linhas'] = $stmtL->fetchAll(PDO::FETCH_COLUMN);

        // Locais
        $stmtLoc = $pdo->prepare("SELECT loc.local FROM cb_pesquisa_locais ploc JOIN cb_locais loc ON ploc.idLocal = loc.idLocal WHERE ploc.idPesquisa = ?");
        $stmtLoc->execute([$pId]);
        $pesq['locais'] = $stmtLoc->fetchAll(PDO::FETCH_COLUMN);

        // Pesquisadores
        $stmtU = $pdo->prepare("SELECT COALESCE(u.nome, u.login) FROM cb_pesquisa_usuarios pu JOIN cb_usuarios u ON pu.idUsuario = u.idusuarios WHERE pu.idPesquisa = ?");
        $stmtU->execute([$pId]);
        $pesq['pesquisadores'] = $stmtU->fetchAll(PDO::FETCH_COLUMN);
    }
    unset($pesq);
} catch (\Exception $e) {}

// Carregar usuários (somente leitura)
$usuarios = [];
try {
    $stmtUsers = $pdo->query("SELECT idusuarios, nome, login, email, cargo, acesso, ativo, data FROM cb_usuarios ORDER BY nome ASC");
    if ($stmtUsers) {
        $usuarios = $stmtUsers->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (\Exception $e) {}

$activeTab = $_GET['tab'] ?? 'pesquisas';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>contaBuzu — Painel de Pesquisas & Equipe</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-page: #f8fafc;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
            --brand-blue: #0054A6;
            --brand-hover: #003d7a;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-page); color: var(--text-main); min-height: 100vh; display: flex; flex-direction: column; }
        .topbar { background: #ffffff; border-bottom: 1px solid var(--border-color); padding: 14px 24px; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 50; }
        .brand-wrap { display: flex; align-items: center; gap: 12px; }
        .brand-logo { width: 38px; height: 38px; border-radius: 10px; background: #eff6ff; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; border: 1px solid #bfdbfe; }
        .brand-title { font-size: 1.15rem; font-weight: 800; color: #0054A6; letter-spacing: -0.3px; }
        .brand-subtitle { font-size: 0.76rem; color: var(--text-muted); font-weight: 600; }
        .top-actions { display: flex; align-items: center; gap: 10px; }
        .btn-top { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px; font-size: 0.84rem; font-weight: 700; text-decoration: none; transition: all 0.15s ease; cursor: pointer; border: 1px solid transparent; }
        .btn-back { background: #ffffff; border-color: var(--border-color); color: #334155; }
        .btn-back:hover { background: #f1f5f9; }
        .btn-logout { background: #fee2e2; color: #dc2626; border-color: #fca5a5; }
        .btn-logout:hover { background: #fecaca; }
        .container { max-width: 1200px; width: 100%; margin: 24px auto; padding: 0 20px; flex: 1; }
        .nav-tabs { display: flex; gap: 8px; border-bottom: 1.5px solid var(--border-color); margin-bottom: 20px; }
        .tab-btn { padding: 12px 20px; font-weight: 700; font-size: 0.9rem; color: var(--text-muted); text-decoration: none; border-bottom: 3px solid transparent; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; margin-bottom: -1.5px; }
        .tab-btn.active { color: var(--brand-blue); border-bottom-color: var(--brand-blue); }
        .tab-btn:hover:not(.active) { color: #1e293b; }
        .card { background: #ffffff; border: 1px solid var(--border-color); border-radius: 14px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow: hidden; margin-bottom: 24px; }
        .card-header { padding: 18px 22px; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: #ffffff; flex-wrap: wrap; gap: 10px; }
        .card-title { font-size: 1.05rem; font-weight: 800; color: #0f172a; }
        .card-desc { font-size: 0.8rem; color: var(--text-muted); margin-top: 2px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; text-align: left; font-size: 0.85rem; }
        th { padding: 12px 16px; font-size: 0.76rem; text-transform: uppercase; color: #64748b; font-weight: 800; letter-spacing: 0.4px; border-bottom: 1px solid var(--border-color); background: #f8fafc; }
        td { padding: 14px 16px; border-bottom: 1px solid #f1f5f9; color: #1e293b; vertical-align: middle; }
        tr:hover td { background: #f8fafc; }
        .badge { display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 999px; font-size: 0.74rem; font-weight: 700; }
        .badge-green { background: #dcfce7; color: #15803d; }
        .badge-gray { background: #f1f5f9; color: #64748b; }
        .badge-blue { background: #eff6ff; color: #1d4ed8; }
        .btn-danger-sm { background: #fee2e2; color: #dc2626; border: 1px solid #fca5a5; padding: 5px 12px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; transition: all 0.15s; }
        .btn-danger-sm:hover { background: #fecaca; }
        .alert { padding: 12px 18px; border-radius: 10px; font-weight: 600; font-size: 0.88rem; margin-bottom: 18px; }
        .alert-success { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
        .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    </style>
</head>
<body>

    <header class="topbar">
        <div class="brand-wrap">
            <div class="brand-logo">🚌</div>
            <div>
                <div class="brand-title">contaBuzu</div>
                <div class="brand-subtitle">Painel de Pesquisas & Equipe</div>
            </div>
        </div>

        <div class="top-actions">
            <span style="font-size: 0.85rem; font-weight: 700; color: #475569; margin-right: 6px;">
                👤 <?php echo htmlspecialchars($loggedNome); ?> 
                <span class="badge badge-blue"><?php echo htmlspecialchars($loggedCargo ?: ($isAdmin ? 'Admin' : 'Gerente')); ?></span>
            </span>
            <a href="index.php" class="btn-top btn-back">
                ⬅️ Voltar ao Início
            </a>
            <a href="logout.php" class="btn-top btn-logout">
                Sair
            </a>
        </div>
    </header>

    <main class="container">
        <?php if ($mensagemSucesso): ?>
            <div class="alert alert-success">✅ <?php echo htmlspecialchars($mensagemSucesso); ?></div>
        <?php endif; ?>
        <?php if ($mensagemErro): ?>
            <div class="alert alert-error">❌ <?php echo htmlspecialchars($mensagemErro); ?></div>
        <?php endif; ?>

        <!-- Navegação de Abas -->
        <nav class="nav-tabs">
            <a href="?tab=pesquisas" class="tab-btn <?php echo ($activeTab === 'pesquisas') ? 'active' : ''; ?>">
                📋 Pesquisas de Campo (<?php echo count($pesquisas); ?>)
            </a>
            <a href="?tab=usuarios" class="tab-btn <?php echo ($activeTab === 'usuarios') ? 'active' : ''; ?>">
                👥 Usuários & Fiscais (<?php echo count($usuarios); ?>)
            </a>
        </nav>

        <?php if ($activeTab === 'pesquisas'): ?>
            <!-- ABA 1: PESQUISAS DE CAMPO -->
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Pesquisas Cadastradas</h2>
                        <p class="card-desc">Visualize os detalhes das pesquisas gerenciadas por você e encerre-as quando o trabalho de campo for concluído.</p>
                    </div>
                    <a href="index.php?tab=contador&modo=gerente" class="btn-top" style="background: #0054A6; color: #ffffff;">
                        ➕ Nova Pesquisa
                    </a>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Pesquisa</th>
                                <th>Transporte</th>
                                <th>Viagem</th>
                                <th>Linhas Atribuídas</th>
                                <th>Locais Atribuídos</th>
                                <th>Pesquisadores Vinculados</th>
                                <th>Início</th>
                                <th>Status</th>
                                <th style="text-align: center;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pesquisas)): ?>
                                <tr>
                                    <td colspan="9" style="text-align: center; padding: 40px; color: #94a3b8;">
                                        Nenhuma pesquisa cadastrada no momento.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($pesquisas as $p): ?>
                                    <tr>
                                        <td>
                                            <strong style="color: #0f172a; font-size: 0.92rem;"><?php echo htmlspecialchars($p['nome']); ?></strong>
                                            <div style="font-size: 0.74rem; color: #94a3b8;">ID #<?php echo $p['idPesquisa']; ?> | Coordenador: <?php echo htmlspecialchars($p['gerenteNome']); ?></div>
                                        </td>
                                        <td>
                                            <span class="badge badge-blue"><?php echo strtoupper(htmlspecialchars($p['tipoTransporte'] ?? 'STCO')); ?></span>
                                        </td>
                                        <td>
                                            <?php echo !empty($p['viagem']) ? htmlspecialchars($p['viagem']) : '<span style="color:#94a3b8;">Livre</span>'; ?>
                                        </td>
                                        <td>
                                            <?php 
                                                if (!empty($p['linhas'])) {
                                                    echo '<div style="display:flex; flex-wrap:wrap; gap:4px; max-width:220px;">';
                                                    foreach ($p['linhas'] as $lNum) {
                                                        echo '<span style="background:#f1f5f9; padding:2px 6px; border-radius:4px; font-weight:700; font-size:0.75rem;">' . htmlspecialchars($lNum) . '</span>';
                                                    }
                                                    echo '</div>';
                                                } else {
                                                    echo '<span style="color:#94a3b8;">Todas as linhas</span>';
                                                }
                                            ?>
                                        </td>
                                        <td>
                                            <?php 
                                                if (!empty($p['locais'])) {
                                                    echo '<div style="display:flex; flex-wrap:wrap; gap:4px; max-width:220px;">';
                                                    foreach ($p['locais'] as $locNome) {
                                                        echo '<span style="background:#f1f5f9; padding:2px 6px; border-radius:4px; font-size:0.75rem;">' . htmlspecialchars($locNome) . '</span>';
                                                    }
                                                    echo '</div>';
                                                } else {
                                                    echo '<span style="color:#94a3b8;">Todos os locais</span>';
                                                }
                                            ?>
                                        </td>
                                        <td>
                                            <?php 
                                                if (!empty($p['pesquisadores'])) {
                                                    echo '<div style="display:flex; flex-wrap:wrap; gap:4px; max-width:220px;">';
                                                    foreach ($p['pesquisadores'] as $uNome) {
                                                        echo '<span style="background:#eff6ff; color:#1e40af; padding:2px 6px; border-radius:4px; font-size:0.75rem; font-weight:600;">' . htmlspecialchars($uNome) . '</span>';
                                                    }
                                                    echo '</div>';
                                                } else {
                                                    echo '<span style="color:#94a3b8;">Nenhum vinculado</span>';
                                                }
                                            ?>
                                        </td>
                                        <td style="font-size: 0.8rem; color: #64748b; white-space: nowrap;">
                                            <?php echo !empty($p['dataInicio']) ? date('d/m/Y H:i', strtotime($p['dataInicio'])) : '-'; ?>
                                        </td>
                                        <td>
                                            <?php if ($p['status'] === 'em_andamento'): ?>
                                                <span class="badge badge-green">Em Andamento</span>
                                            <?php else: ?>
                                                <span class="badge badge-gray">Concluída</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align: center; white-space: nowrap;">
                                            <?php if ($isAdmin || (int)$p['idGerente'] === $usuarioId): ?>
                                                <a href="index.php?tab=historico&editar_vinculos=<?php echo (int)$p['idPesquisa']; ?>" style="display: inline-block; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 5px 10px; border-radius: 6px; font-weight: 700; font-size: 0.76rem; text-decoration: none; margin-right: 4px;" title="Editar pesquisadores, supervisores e visualizadores vinculados">
                                                    👥 Vínculos
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($p['status'] === 'em_andamento' && ($isAdmin || (int)$p['idGerente'] === $usuarioId)): ?>
                                                <form method="POST" action="painel_pesquisas.php" onsubmit="return confirm('Deseja realmente ENCERRAR esta pesquisa para todos os pesquisadores?');" style="display: inline-block;">
                                                    <input type="hidden" name="action" value="finalizar_pesquisa_gerente">
                                                    <input type="hidden" name="idPesquisa" value="<?php echo $p['idPesquisa']; ?>">
                                                    <button type="submit" class="btn-danger-sm">
                                                        Encerrar
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <span style="color: #cbd5e1;">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php else: ?>
            <!-- ABA 2: USUÁRIOS E FISCAIS (SOMENTE LEITURA - SEM ACESSO A EDIÇÃO) -->
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Usuários & Fiscais Cadastrados</h2>
                        <p class="card-desc">Visualização informativa dos usuários da equipe disponíveis para associação em pesquisas (Acesso somente leitura).</p>
                    </div>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Nome</th>
                                <th>Login</th>
                                <th>E-mail</th>
                                <th>Cargo / Nível</th>
                                <th>Status</th>
                                <th>Data de Cadastro</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($usuarios)): ?>
                                <tr><td colspan="6" style="text-align:center; padding:30px; color:#94a3b8;">Nenhum usuário cadastrado.</td></tr>
                            <?php else: ?>
                                <?php foreach ($usuarios as $u): ?>
                                    <tr>
                                        <td>
                                            <strong style="color: #0f172a;"><?php echo htmlspecialchars($u['nome'] ?? $u['login']); ?></strong>
                                            <div style="font-size: 0.72rem; color: #94a3b8;">ID #<?php echo $u['idusuarios']; ?></div>
                                        </td>
                                        <td>
                                            <code><?php echo htmlspecialchars($u['login']); ?></code>
                                        </td>
                                        <td style="color: #64748b;">
                                            <?php echo !empty($u['email']) ? htmlspecialchars($u['email']) : '<span style="color:#cbd5e1;">Não informado</span>'; ?>
                                        </td>
                                        <td>
                                            <?php 
                                                $uCargo = $u['cargo'] ?? '';
                                                $uAcesso = (int)$u['acesso'];
                                                if ($uAcesso === 1 || strcasecmp($uCargo, 'administrador') === 0) {
                                                    echo '<span class="badge" style="background:#faf5ff; color:#7c3aed; border:1px solid #f3e8ff;">Administrador</span>';
                                                } elseif ($uAcesso === 2 || strcasecmp($uCargo, 'gerente') === 0) {
                                                    echo '<span class="badge" style="background:#e0e7ff; color:#4338ca; border:1px solid #c7d2fe;">Gerente</span>';
                                                } else {
                                                    echo '<span class="badge" style="background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe;">Pesquisador</span>';
                                                }
                                            ?>
                                        </td>
                                        <td>
                                            <?php if (isset($u['ativo']) && (int)$u['ativo'] === 1): ?>
                                                <span class="badge badge-green">Ativo</span>
                                            <?php else: ?>
                                                <span class="badge badge-gray">Inativo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="font-size: 0.8rem; color: #64748b;">
                                            <?php echo !empty($u['data']) ? date('d/m/Y', strtotime($u['data'])) : '-'; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </main>

</body>
</html>
