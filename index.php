<?php
@ini_set('display_errors', '1');
@ini_set('display_startup_errors', '1');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Proteção da página: requer login ativo
if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'db.php';

if (!function_exists('formatarNumeroVeiculo')) {
    function formatarNumeroVeiculo($val) {
        $val = (string)$val;
        $limpo = preg_replace('/^\s*prefixo[:\s-]*/i', '', $val);
        $limpo = trim($limpo);
        return $limpo !== '' ? $limpo : trim($val);
    }
}

$usuarioId = (int)$_SESSION['usuario_id'];

// Sincroniza privilégios do usuário diretamente com o banco de dados e valida status ativo
try {
    $stmtUserCheck = $pdo->prepare("SELECT acesso, cargo, nome, login, ativo FROM usuarios WHERE idusuarios = ? LIMIT 1");
    $stmtUserCheck->execute([$usuarioId]);
    $userData = $stmtUserCheck->fetch();
    if ($userData) {
        if (isset($userData['ativo']) && (int)$userData['ativo'] === 0) {
            session_unset();
            session_destroy();
            header('Location: login.php?erro=inativo');
            exit;
        }
        $_SESSION['acesso'] = (int)$userData['acesso'];
        $_SESSION['cargo']  = isset($userData['cargo']) ? $userData['cargo'] : '';
        $_SESSION['nome']   = $userData['nome'];
        $_SESSION['login']  = $userData['login'];
        $_SESSION['ativo']  = (int)$userData['ativo'];
    } else {
        session_unset();
        session_destroy();
        header('Location: login.php');
        exit;
    }
} catch (PDOException $e) {
    // Em caso de erro na consulta, utiliza valores prévios da sessão
}

$loggedNome   = isset($_SESSION['nome']) ? $_SESSION['nome'] : 'Usuário';
$loggedLogin  = isset($_SESSION['login']) ? $_SESSION['login'] : '';
$loggedAcesso = isset($_SESSION['acesso']) ? (int)$_SESSION['acesso'] : 0;
$loggedCargo  = isset($_SESSION['cargo']) ? trim((string)$_SESSION['cargo']) : '';

// Definição de permissões e papéis
$isAdmin             = ($loggedAcesso === 1) || (strcasecmp($loggedCargo, 'administrador') === 0) || (strcasecmp($loggedCargo, 'admin') === 0);
$isGerente           = ($loggedAcesso === 2) || (strcasecmp($loggedCargo, 'coordenador') === 0) || (strcasecmp($loggedCargo, 'gerente') === 0);
$isVisualizador      = ($loggedAcesso === 3) || (strcasecmp($loggedCargo, 'visualizador') === 0) || (strcasecmp($loggedCargo, 'observador') === 0);
$isSupervisor        = ($loggedAcesso === 4) || (strcasecmp($loggedCargo, 'supervisor') === 0);
$isPesquisador       = (!$isAdmin && !$isGerente && !$isVisualizador && !$isSupervisor);
$canSeeDashboardOnly = ($isAdmin || $isVisualizador || $isSupervisor);
$canViewAllContagens = ($isAdmin || $isGerente || $isVisualizador || $isSupervisor);

// Inicial da foto / avatar
$nameParts = explode(' ', trim((string)$loggedNome));
$initials = '';
if (count($nameParts) > 0 && $nameParts[0] !== '') {
    $initials = strtoupper(substr($nameParts[0], 0, 1));
    if (count($nameParts) > 1) {
        $initials .= strtoupper(substr($nameParts[count($nameParts) - 1], 0, 1));
    }
}
if (!$initials) $initials = 'US';

$mensagemSucesso = '';
$mensagemErro = '';
$sessaoRecemEncerrada = null;

if (!function_exists('calcPercentualStr')) {
    function calcPercentualStr($total, $capacidade = null) {
        $t = (int)$total;
        $cap = ($capacidade !== null) ? (int)$capacidade : 0;
        if ($cap > 0) {
            return round(($t / $cap) * 100) . '%';
        }
        if ($t >= 100) return '120%';
        if ($t >= 82) return '100%';
        if ($t >= 54) return '65%';
        if ($t >= 42) return '50%';
        if ($t >= 30) return '35%';
        if ($t >= 13) return '15%';
        return '0%';
    }
}

if (!function_exists('cbGetVeiculoTable')) {
    function cbGetVeiculoTable($pdo) {
        static $tbl = null;
        if ($tbl !== null) return $tbl;
        $tbl = 'veiculo';
        try {
            $chk = $pdo->query("SHOW TABLES LIKE 'veiculo'");
            if (!$chk || count($chk->fetchAll()) === 0) {
                $chk2 = $pdo->query("SHOW TABLES LIKE 'veiculos'");
                if ($chk2 && count($chk2->fetchAll()) > 0) {
                    $tbl = 'veiculos';
                }
            }
        } catch (\Exception $e) {}
        return $tbl;
    }
}

if (!function_exists('cbIsModoNaoInformado')) {
    function cbIsModoNaoInformado($idPesquisa) {
        $idPesquisa = (int)$idPesquisa;
        if ($idPesquisa <= 0) return false;
        return !empty($_SESSION['cb_modo_veiculo'][$idPesquisa]) && $_SESSION['cb_modo_veiculo'][$idPesquisa] === 'nao_informado';
    }
}

if (!function_exists('cbRenderBadgeOperacaoHtml')) {
    function cbRenderBadgeOperacaoHtml($opStr, $temEmb = null, $temDes = null) {
        if ($temEmb !== null && $temDes !== null) {
            if ($temEmb && $temDes) {
                return '<span style="display: inline-flex; align-items: center; gap: 4px; flex-wrap: wrap; justify-content: center;">'
                    . '<span style="display: inline-flex; align-items: center; gap: 3px; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 700; background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0;">↑ Embarque</span>'
                    . '<span style="display: inline-flex; align-items: center; gap: 3px; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 700; background: #ffe4e6; color: #be123c; border: 1px solid #fecdd3;">↓ Desembarque</span>'
                    . '</span>';
            } elseif ($temDes) {
                $opStr = 'Desembarque';
            } else {
                $opStr = 'Embarque';
            }
        }
        $lower = strtolower(trim((string)$opStr));
        if (strpos($lower, 'desemb') !== false || $lower === 'volta') {
            return '<span style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; background: #ffe4e6; color: #be123c; border: 1px solid #fecdd3;">↓ Desembarque</span>';
        }
        if (strpos($lower, 'ocup') !== false) {
            return '<span style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; background: #fef3c7; color: #b45309; border: 1px solid #fde68a;">📊 Ocupação</span>';
        }
        return '<span style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0;">↑ Embarque</span>';
    }
}

if (!function_exists('veiculoCorrespondeTipoTransporte')) {
    function veiculoCorrespondeTipoTransporte($prefixo, $tipoTransporte) {
        if (empty($tipoTransporte)) return true;
        $tipo = strtolower(trim((string)$tipoTransporte));
        $val = formatarNumeroVeiculo($prefixo);
        $digitos = preg_replace('/\D/', '', $val);
        if ($digitos === '') return false;

        if ($tipo === 'stco') {
            return ($digitos[0] === '2' || $digitos[0] === '3');
        }
        if ($tipo === 'brt') {
            return ($digitos[0] === '4');
        }
        return true;
    }
}

if (!function_exists('cbObterSessaoUsuario')) {
    function cbObterSessaoUsuario($pdo, $usuarioId, $idPesquisa = null) {
        $usuarioId = (int)$usuarioId;
        $params = [$usuarioId];
        $whereP = "";
        if (!empty($idPesquisa)) {
            $whereP = " AND (pp.idPesquisa = ? OR pp.idPesquisaPesquisador = ?) ";
            $params[] = (int)$idPesquisa;
            $params[] = (int)$idPesquisa;
        }
        try {
            $stmt = $pdo->prepare("
                SELECT pp.*, pp.idPesquisa as idContagem, 'sessao' as origem,
                       p.nome as pesquisaNome, p.idGerente, p.tipoTransporte,
                       COALESCE(pp.viagem, p.viagem) as viagem,
                       COALESCE(pp.viagem, p.viagem) as sentido,
                       COALESCE(uGer.nome, uGer.login, 'Gerente') as gerenteNome,
                       l.numero as linhaNumero, l.descricao as linhaDescricao,
                       v.prefixo as veiculoPrefixo, v.placa as veiculoPlaca,
                       loc.local as nomeLocal
                FROM cb_pesquisa_pesquisador pp
                JOIN cb_pesquisa p ON pp.idPesquisa = p.idPesquisa
                LEFT JOIN cb_usuarios uGer ON p.idGerente = uGer.idusuarios
                LEFT JOIN cb_linha l ON pp.idLinha = l.idLinha
                LEFT JOIN cb_veiculo v ON pp.idVeiculo = v.idVeiculo
                LEFT JOIN cb_locais loc ON pp.idLocal = loc.idLocal
                WHERE pp.idUsuario = ? AND pp.status = 'ativa' AND p.status = 'em_andamento' $whereP
                ORDER BY pp.idPesquisaPesquisador DESC LIMIT 1
            ");
            $stmt->execute($params);
            $res = $stmt->fetch();
            if ($res) return $res;
        } catch (\Exception $exS) {}

        return null;
    }
}

if (!function_exists('cbFetchLogsSessao')) {
    function cbFetchLogsSessao($pdo, $idPesquisaPesquisador, $limit = 15) {
        $idPP = (int)$idPesquisaPesquisador;
        $limit = max(1, (int)$limit);
        if ($idPP <= 0) return [];
        $stmtLogs = $pdo->prepare("
            SELECT c.*, c.idContagem as idRegistro, DATE_FORMAT(c.dataHora, '%H:%i:%s') as horaFormatada,
                   v.prefixo as veiculoPrefixo, v.placa as veiculoPlaca, v.capacidade as veiculoCapacidade
            FROM cb_contagem c
            LEFT JOIN cb_veiculoPesquisado vp ON c.idVeiculoPesquisado = vp.idVeiculoPesquisado
            LEFT JOIN cb_veiculo v ON vp.idVeiculo = v.idVeiculo
            WHERE c.idPesquisaPesquisador = ?
            ORDER BY c.idContagem DESC LIMIT $limit
        ");
        $stmtLogs->execute([$idPP]);
        return $stmtLogs->fetchAll();
    }
}

if (isset($_GET['login']) && $_GET['login'] === 'success') {
    $mensagemSucesso = "Bem-vindo ao sistema contaBuzu, " . htmlspecialchars($loggedNome) . "!";
}

// ==========================================
// ENDPOINT AJAX: REGISTROS E GRÁFICOS DE UMA PESQUISA (MODAL)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax_pesquisa_registros']) && $_GET['ajax_pesquisa_registros'] == '1') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isAdmin && !$isGerente && !$isVisualizador && !$isSupervisor) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
        exit;
    }
    $idPesqReq = isset($_GET['idPesquisa']) ? (int)$_GET['idPesquisa'] : 0;
    if ($idPesqReq <= 0) {
        echo json_encode(['success' => false, 'message' => 'Pesquisa inválida.']);
        exit;
    }
    try {
        $stmtPInfo = $pdo->prepare("
            SELECT p.idPesquisa, p.nome, p.status, p.tipoTransporte, p.viagem, p.idGerente,
                   COALESCE(u.nome, u.login, 'Gerente') as gerenteNome
            FROM cb_pesquisa p
            LEFT JOIN cb_usuarios u ON p.idGerente = u.idusuarios
            WHERE p.idPesquisa = ? AND LOWER(COALESCE(p.status, '')) != 'cancelada'
        ");
        $stmtPInfo->execute([$idPesqReq]);
        $pInfo = $stmtPInfo->fetch(PDO::FETCH_ASSOC);
        if (!$pInfo) {
            echo json_encode(['success' => false, 'message' => 'Pesquisa não encontrada.']);
            exit;
        }
        if ($isGerente && !$isAdmin && (int)$pInfo['idGerente'] !== (int)$usuarioId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Você só pode visualizar registros de suas próprias pesquisas.']);
            exit;
        }
        if ($isVisualizador && !$isAdmin) {
            $stmtChkVis = $pdo->prepare("SELECT 1 FROM cb_pesquisa_visualizadores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
            $stmtChkVis->execute([$idPesqReq, $usuarioId]);
            if (!$stmtChkVis->fetchColumn()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Você não está vinculado como visualizador desta pesquisa.']);
                exit;
            }
        }
        if ($isSupervisor && !$isAdmin && !$isVisualizador) {
            $stmtChkSup = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
            $stmtChkSup->execute([$idPesqReq, $usuarioId]);
            if (!$stmtChkSup->fetchColumn()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Você não está vinculado como supervisor desta pesquisa.']);
                exit;
            }
        }

        $targetEmpTbl = 'cb_empresa';
        $empNomeSql = "COALESCE(NULLIF(e.nome, ''), 'PLATAFORMA')";
        try {
            $chkEmp = $pdo->query("SHOW TABLES LIKE 'cb_empresa'");
            if (!$chkEmp || count($chkEmp->fetchAll()) === 0) $targetEmpTbl = 'empresa';
            $chkColE = $pdo->query("SHOW COLUMNS FROM `$targetEmpTbl` LIKE 'nomeEmpresa'");
            if ($chkColE && count($chkColE->fetchAll()) > 0) {
                $empNomeSql = "COALESCE(NULLIF(e.nome, ''), NULLIF(e.nomeEmpresa, ''), 'PLATAFORMA')";
            }
        } catch (\Exception $exE) {}

        $stmtReg = $pdo->prepare("
            SELECT
                c.idPesquisa,
                c.idPesquisaPesquisador,
                c.idLinha,
                ct.idContagem as idContagemExibir,
                COALESCE(DATE_FORMAT(ct.dataHora, '%d/%m/%Y'), DATE_FORMAT(c.dataInicio, '%d/%m/%Y'), '') as dataFormatada,
                COALESCE(DATE_FORMAT(ct.dataHora, '%H:%i:%s'), DATE_FORMAT(c.dataInicio, '%H:%i:%s'), '00:00:00') as horaFormatada,
                $empNomeSql as empresaNome,
                COALESCE(loc.local, 'Estação Lapa') as localNome,
                COALESCE(NULLIF(l.numero, ''), CONCAT('Linha #', c.idLinha)) as linhaNumero,
                COALESCE(l.descricao, l.linha, '') as linhaDescricao,
                COALESCE(NULLIF(v_vp.prefixo, 0), v_vp.placa, NULLIF(v.prefixo, 0), v.placa, 'S/ Veículo') as veiculoPrefixo,
                COALESCE(v_vp.capacidade, v.capacidade) as veiculoCapacidade,
                NULLIF(COALESCE(c.viagem, p.viagem), '') as sentido,
                COALESCE(NULLIF(c.tipoOperacao, ''), 'Embarque') as tipoOperacao,
                COALESCE(u.nome, u.login, CONCAT('Pesquisador #', c.idUsuario)) as pesquisadorNome,
                CASE WHEN LOWER(c.tipoOperacao) IN ('embarque', 'ida') THEN ct.quantidade ELSE 0 END as embarques,
                CASE WHEN LOWER(c.tipoOperacao) IN ('desembarque', 'volta') THEN ct.quantidade ELSE 0 END as desembarques,
                CASE WHEN LOWER(c.tipoOperacao) IN ('ocupação', 'ocupacao') THEN ct.quantidade ELSE 0 END as ocupacaoInformada
            FROM cb_contagem ct
            JOIN cb_pesquisa_pesquisador c ON ct.idPesquisaPesquisador = c.idPesquisaPesquisador
            JOIN cb_pesquisa p ON c.idPesquisa = p.idPesquisa
            LEFT JOIN cb_usuarios u ON c.idUsuario = u.idusuarios
            LEFT JOIN cb_linha l ON c.idLinha = l.idLinha
            LEFT JOIN cb_veiculo v ON c.idVeiculo = v.idVeiculo
            LEFT JOIN cb_locais loc ON c.idLocal = loc.idLocal
            LEFT JOIN cb_veiculoPesquisado vp ON ct.idVeiculoPesquisado = vp.idVeiculoPesquisado
            LEFT JOIN cb_veiculo v_vp ON vp.idVeiculo = v_vp.idVeiculo
            LEFT JOIN `$targetEmpTbl` e ON COALESCE(v_vp.idEmpresa, v.idEmpresa, l.idEmpresa) = e.idEmpresa
            WHERE c.idPesquisa = ? AND ct.quantidade >= 0
            ORDER BY COALESCE(ct.dataHora, c.dataInicio) DESC, ct.idContagem DESC
        ");
        $stmtReg->execute([$idPesqReq]);
        $rawRows = $stmtReg->fetchAll(PDO::FETCH_ASSOC);

        $calcOcup = function($tot, $cap = null) {
            $c = ($cap !== null) ? (int)$cap : 0;
            if ($c > 0) return (int)round(((float)$tot / $c) * 100);
            if ($tot >= 100) return 120;
            if ($tot >= 82) return 100;
            if ($tot >= 54) return 65;
            if ($tot >= 42) return 50;
            if ($tot >= 30) return 35;
            if ($tot >= 13) return 15;
            return 0;
        };

        $registros = [];
        $totEmb = 0; $totDes = 0; $totPax = 0;
        $linhasAgg = [];
        $horasLabelsSet = [];
        $lineHourAgg = [];

        foreach ($rawRows as $r) {
            $e = (int)$r['embarques'];
            $d = (int)$r['desembarques'];
            $oInf = (int)$r['ocupacaoInformada'];
            $pax = max($e, $d);
            if ($pax === 0 && $oInf > 0) $pax = $oInf;
            $ocup = $calcOcup($pax, $r['veiculoCapacidade'] ?? null);

            $totEmb += $e;
            $totDes += $d;
            $totPax += $pax;

            $veicFmt = function_exists('formatarNumeroVeiculo') ? formatarNumeroVeiculo($r['veiculoPrefixo']) : $r['veiculoPrefixo'];
            $registros[] = [
                'id' => '#' . $r['idContagemExibir'],
                'data' => $r['dataFormatada'],
                'hora' => $r['horaFormatada'],
                'empresa' => $r['empresaNome'],
                'local' => $r['localNome'],
                'linhaNumero' => $r['linhaNumero'],
                'linhaDescricao' => $r['linhaDescricao'],
                'veiculo' => $veicFmt,
                'viagem' => !empty($r['sentido']) ? $r['sentido'] : '-',
                'operacao' => $r['tipoOperacao'],
                'passageiros' => $pax,
                'ocupacao' => $ocup,
                'pesquisador' => $r['pesquisadorNome']
            ];

            $lKey = $r['linhaNumero'];
            $lFull = $r['linhaNumero'] . (!empty($r['linhaDescricao']) ? ' - ' . $r['linhaDescricao'] : '');
            if (!isset($linhasAgg[$lKey])) {
                $linhasAgg[$lKey] = ['label' => $lKey, 'fullLabel' => $lFull, 'pax' => 0, 'emb' => 0, 'des' => 0, 'somaOcup' => 0, 'cnt' => 0];
            }
            $linhasAgg[$lKey]['pax'] += $pax;
            $linhasAgg[$lKey]['emb'] += $e;
            $linhasAgg[$lKey]['des'] += $d;
            $linhasAgg[$lKey]['somaOcup'] += $ocup;
            $linhasAgg[$lKey]['cnt']++;

            $hPart = substr((string)$r['horaFormatada'], 0, 2) . ':00';
            $horasLabelsSet[$hPart] = true;
            if (!isset($lineHourAgg[$lKey])) $lineHourAgg[$lKey] = ['label' => $lFull, 'horas' => []];
            if (!isset($lineHourAgg[$lKey]['horas'][$hPart])) $lineHourAgg[$lKey]['horas'][$hPart] = ['somaOcup' => 0, 'cnt' => 0, 'pax' => 0];
            $lineHourAgg[$lKey]['horas'][$hPart]['somaOcup'] += $ocup;
            $lineHourAgg[$lKey]['horas'][$hPart]['cnt']++;
            $lineHourAgg[$lKey]['horas'][$hPart]['pax'] += $pax;
        }

        $horasLabels = array_keys($horasLabelsSet);
        sort($horasLabels);
        $linhasDatasets = [];
        foreach ($lineHourAgg as $lk => $ld) {
            $ocupArr = [];
            foreach ($horasLabels as $hl) {
                if (isset($ld['horas'][$hl]) && $ld['horas'][$hl]['cnt'] > 0) {
                    $ocupArr[] = round($ld['horas'][$hl]['somaOcup'] / $ld['horas'][$hl]['cnt'], 1);
                } else {
                    $ocupArr[] = 0;
                }
            }
            $linhasDatasets[] = ['label' => $ld['label'], 'ocupacao' => $ocupArr];
        }

        $barLabels = []; $barFull = []; $barOcup = []; $barPax = []; $barEmb = []; $barDes = [];
        foreach ($linhasAgg as $la) {
            $barLabels[] = $la['label'];
            $barFull[] = $la['fullLabel'];
            $barOcup[] = $la['cnt'] > 0 ? round($la['somaOcup'] / $la['cnt'], 1) : 0;
            $barPax[] = $la['pax'];
            $barEmb[] = $la['emb'];
            $barDes[] = $la['des'];
        }

        echo json_encode([
            'success' => true,
            'pesquisa' => $pInfo,
            'totais' => [
                'registros' => count($registros),
                'passageiros' => $totPax,
                'embarques' => $totEmb,
                'desembarques' => $totDes
            ],
            'registros' => $registros,
            'charts' => [
                'embarques' => $totEmb,
                'desembarques' => $totDes,
                'horas' => ['labels' => $horasLabels, 'linhasDatasets' => $linhasDatasets],
                'linhas' => [
                    'labels' => $barLabels,
                    'fullLabels' => $barFull,
                    'ocupacao' => $barOcup,
                    'passageiros' => $barPax,
                    'embarques' => $barEmb,
                    'desembarques' => $barDes
                ]
            ]
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Exception $ex) {
        echo json_encode(['success' => false, 'message' => 'Erro ao carregar registros: ' . $ex->getMessage()]);
    }
    exit;
}

// ==========================================
// ENDPOINT AJAX: OBSERVAÇÕES GERAIS PENDENTES DE UMA PESQUISA
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax_obs_gerais_pesquisa']) && $_GET['ajax_obs_gerais_pesquisa'] == '1') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isAdmin && !$isGerente && !$isSupervisor) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
        exit;
    }
    $idPesqReq = isset($_GET['idPesquisa']) ? (int)$_GET['idPesquisa'] : 0;
    if ($idPesqReq <= 0) {
        echo json_encode(['success' => false, 'message' => 'Pesquisa inválida.']);
        exit;
    }
    try {
        $stmtPChk = $pdo->prepare("SELECT idPesquisa, nome, idGerente FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
        $stmtPChk->execute([$idPesqReq]);
        $pChk = $stmtPChk->fetch(PDO::FETCH_ASSOC);
        if (!$pChk) {
            echo json_encode(['success' => false, 'message' => 'Pesquisa não encontrada.']);
            exit;
        }
        if ($isGerente && !$isAdmin && (int)$pChk['idGerente'] !== (int)$usuarioId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sem permissão nesta pesquisa.']);
            exit;
        }
        if ($isGerente && !$isAdmin) {
                $pesqIdCoordChk = $idPesquisa;
                if ($pesqIdCoordChk <= 0 && $idContagem > 0) {
                    $stmtGetPC = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetPC->execute([$idContagem]);
                    $pesqIdCoordChk = (int)$stmtGetPC->fetchColumn();
                }
                $stmtChkCoordEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa WHERE idPesquisa = ? AND idGerente = ? LIMIT 1");
                $stmtChkCoordEd->execute([$pesqIdCoordChk, $usuarioId]);
                if ($pesqIdCoordChk <= 0 || !$stmtChkCoordEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você só pode editar registros de suas próprias pesquisas.']);
                    exit;
                }
            }

            if ($isSupervisor && !$isAdmin && !$isGerente) {
            $stmtSupChk = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
            $stmtSupChk->execute([$idPesqReq, $usuarioId]);
            if (!$stmtSupChk->fetchColumn()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Você não está vinculado a esta pesquisa.']);
                exit;
            }
        }
        $vTblOg = cbGetVeiculoTable($pdo);
        $stmtOg = $pdo->prepare("
            SELECT og.*,
                   COALESCE(u.nome, u.login, CONCAT('Pesquisador #', og.idUsuario)) as pesquisadorNome,
                   COALESCE(NULLIF(l.numero, ''), CONCAT('Linha #', og.idLinha)) as linhaNumero,
                   COALESCE(l.descricao, l.linha, '') as linhaDescricao,
                   COALESCE(loc.local, 'Não informado') as localNome,
                   COALESCE(NULLIF(v.prefixo, 0), v.placa, 'S/ Veículo') as veiculoPrefixo
            FROM cb_observacoes_gerais og
            LEFT JOIN cb_usuarios u ON og.idUsuario = u.idusuarios
            LEFT JOIN cb_linha l ON og.idLinha = l.idLinha
            LEFT JOIN cb_locais loc ON og.idLocal = loc.idLocal
            LEFT JOIN `$vTblOg` v ON og.idVeiculo = v.idVeiculo
            WHERE og.idPesquisa = ? AND og.status = 'pendente'
            ORDER BY og.idObsGeral DESC
        ");
        $stmtOg->execute([$idPesqReq]);
        $rowsOg = $stmtOg->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rowsOg as &$rog) {
            if (function_exists('formatarNumeroVeiculo') && $rog['veiculoPrefixo'] !== 'S/ Veículo') {
                $rog['veiculoPrefixo'] = formatarNumeroVeiculo($rog['veiculoPrefixo']);
            }
        }
        unset($rog);
        echo json_encode(['success' => true, 'pesquisaNome' => $pChk['nome'], 'observacoes' => $rowsOg], JSON_UNESCAPED_UNICODE);
    } catch (\Exception $ex) {
        echo json_encode(['success' => false, 'message' => 'Erro: ' . $ex->getMessage()]);
    }
    exit;
}

// ==========================================
// ENDPOINT AJAX: VÍNCULOS DE UMA PESQUISA (PESQUISADORES, SUPERVISORES, VISUALIZADORES)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax_vinculos_pesquisa']) && $_GET['ajax_vinculos_pesquisa'] == '1') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isAdmin && !$isGerente && !$isSupervisor) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
        exit;
    }
    $idPesqV = isset($_GET['idPesquisa']) ? (int)$_GET['idPesquisa'] : 0;
    if ($idPesqV <= 0) {
        echo json_encode(['success' => false, 'message' => 'Pesquisa inválida.']);
        exit;
    }
    try {
        $stmtPChk = $pdo->prepare("SELECT idPesquisa, nome, idGerente, tipoTransporte, viagem, modoContagem, observacaoGeral, status FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
        $stmtPChk->execute([$idPesqV]);
        $pChk = $stmtPChk->fetch(PDO::FETCH_ASSOC);
        if (!$pChk) {
            echo json_encode(['success' => false, 'message' => 'Pesquisa não encontrada.']);
            exit;
        }
        if ($isGerente && !$isAdmin && (int)$pChk['idGerente'] !== (int)$usuarioId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Você só pode editar suas próprias pesquisas.']);
            exit;
        }
        if ($isSupervisor && !$isAdmin && !$isGerente) {
            $stChkS = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
            $stChkS->execute([$idPesqV, $usuarioId]);
            if (!$stChkS->fetchColumn()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Você não está vinculado como supervisor desta pesquisa.']);
                exit;
            }
        }
        $podeEditarPesqSup = true;
        $stP = $pdo->prepare("SELECT idUsuario FROM cb_pesquisa_usuarios WHERE idPesquisa = ?");
        $stP->execute([$idPesqV]);
        $stS = $pdo->prepare("SELECT idUsuario FROM cb_pesquisa_supervisores WHERE idPesquisa = ?");
        $stS->execute([$idPesqV]);
        $stV = $pdo->prepare("SELECT idUsuario FROM cb_pesquisa_visualizadores WHERE idPesquisa = ?");
        $stV->execute([$idPesqV]);
        $stL = $pdo->prepare("SELECT idLinha FROM cb_pesquisa_linhas WHERE idPesquisa = ?");
        $stL->execute([$idPesqV]);
        $stLoc = $pdo->prepare("SELECT idLocal FROM cb_pesquisa_locais WHERE idPesquisa = ?");
        $stLoc->execute([$idPesqV]);
        echo json_encode([
            'success' => true,
            'idPesquisa' => $idPesqV,
            'pesquisaNome' => $pChk['nome'],
            'tipoTransporte' => $pChk['tipoTransporte'] ?? 'stco',
            'viagem' => $pChk['viagem'] ?? '',
            'modoContagem' => $pChk['modoContagem'] ?? 'livre',
            'observacaoGeral' => $pChk['observacaoGeral'] ?? '',
            'pesquisaStatus' => $pChk['status'] ?? '',
            'podeEditarPesqSup' => $podeEditarPesqSup,
            'linhas' => array_map('intval', $stL->fetchAll(PDO::FETCH_COLUMN)),
            'locais' => array_map('intval', $stLoc->fetchAll(PDO::FETCH_COLUMN)),
            'pesquisadores' => array_map('intval', $stP->fetchAll(PDO::FETCH_COLUMN)),
            'supervisores' => array_map('intval', $stS->fetchAll(PDO::FETCH_COLUMN)),
            'visualizadores' => array_map('intval', $stV->fetchAll(PDO::FETCH_COLUMN))
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Exception $ex) {
        echo json_encode(['success' => false, 'message' => 'Erro: ' . $ex->getMessage()]);
    }
    exit;
}

// ==========================================
// PROCESSAMENTO DE AÇÕES (POST / AJAX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') || isset($_POST['ajax']);
    $action = isset($_POST['action']) ? trim($_POST['action']) : '';

    $supervisorAllowedActions = ['admin_editar_registro_dashboard', 'decidir_observacao_registro', 'decidir_observacao_geral', 'criar_registro_superior', 'editar_vinculos_pesquisa'];
    if ($isVisualizador || ($isSupervisor && !in_array($action, $supervisorAllowedActions, true))) {
        if ($isAjax) {
            echo json_encode(['success' => false, 'message' => 'Acesso negado: sua conta não tem permissão para realizar esta ação.']);
            exit;
        }
        header('Location: index.php?tab=historico');
        exit;
    }

    try {
        // -------------------------------------------------------------
        // AÇÃO 0.1: CRIAR PESQUISA (EXCLUSIVO PARA GERENTES E ADMINS)
        // -------------------------------------------------------------
        if ($action === 'criar_pesquisa_gerente') {
            if (!$isAdmin && !$isGerente) {
                if ($isAjax) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: apenas gerentes e administradores podem criar pesquisas.']);
                    exit;
                }
                $mensagemErro = "Apenas gerentes e administradores podem criar novas pesquisas.";
            } else {
                $nomePesquisa   = !empty($_POST['nome']) ? trim($_POST['nome']) : ('Pesquisa ' . date('d/m/Y H:i'));
                $tipoTransporte = !empty($_POST['tipoTransporte']) ? trim($_POST['tipoTransporte']) : 'stco';
                $modoContagem   = (isset($_POST['modoContagem']) && strtolower(trim((string)$_POST['modoContagem'])) === 'percentual') ? 'percentual' : 'livre';
                $observacaoGeralPesq = isset($_POST['observacaoGeral']) ? trim((string)$_POST['observacaoGeral']) : null;
                $viagem         = !empty($_POST['viagem']) ? trim($_POST['viagem']) : null;
                $linhasSel      = isset($_POST['linhas']) ? (array)$_POST['linhas'] : [];
                $locaisSel      = isset($_POST['locais']) ? (array)$_POST['locais'] : [];
                $usuariosSel    = isset($_POST['usuarios']) ? (array)$_POST['usuarios'] : [];
                $opcaoVeicGer   = isset($_POST['opcaoVeiculo']) ? trim((string)$_POST['opcaoVeiculo']) : '';
                $veicSelRaw     = isset($_POST['veiculosSelecionados']) ? trim((string)$_POST['veiculosSelecionados']) : '';
                $veiculosSel    = ($opcaoVeicGer === 'nao_informado') ? [] : array_values(array_filter(array_unique(array_map('intval', explode(',', $veicSelRaw)))));
                if ($opcaoVeicGer !== 'nao_informado' && isset($_POST['veiculos']) && is_array($_POST['veiculos'])) {
                    foreach ($_POST['veiculos'] as $vPostId) {
                        $vPostInt = (int)$vPostId;
                        if ($vPostInt > 0 && !in_array($vPostInt, $veiculosSel)) {
                            $veiculosSel[] = $vPostInt;
                        }
                    }
                }

                $viagemStr = (string)($viagem ?? '');
                $viagemEnum = (strcasecmp($viagemStr, 'Volta') === 0) ? 'Volta' : ((strcasecmp($viagemStr, 'Ida') === 0) ? 'Ida' : null);

                $stmtNewP = $pdo->prepare("
                    INSERT INTO cb_pesquisa 
                        (nome, idGerente, idSistema, tipoTransporte, viagem, modoContagem, observacaoGeral, status, totalPassageiros, dataInicio) 
                    VALUES 
                        (?, ?, 5, ?, ?, ?, ?, 'em_andamento', 0, NOW())
                ");
                $stmtNewP->execute([$nomePesquisa, $usuarioId, $tipoTransporte, $viagemEnum, $modoContagem, $observacaoGeralPesq]);
                $novoIdPesquisa = (int)$pdo->lastInsertId();

                if (!empty($linhasSel)) {
                    $stmtLin = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_linhas (idPesquisa, idLinha) VALUES (?, ?)");
                    foreach ($linhasSel as $lId) {
                        $lId = (int)$lId;
                        if ($lId > 0) $stmtLin->execute([$novoIdPesquisa, $lId]);
                    }
                }

                if (!empty($locaisSel)) {
                    $stmtLoc = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_locais (idPesquisa, idLocal) VALUES (?, ?)");
                    foreach ($locaisSel as $locId) {
                        $locId = (int)$locId;
                        if ($locId > 0) $stmtLoc->execute([$novoIdPesquisa, $locId]);
                    }
                }

                if (!empty($usuariosSel)) {
                    $stmtUsu = $pdo->prepare("
                        INSERT IGNORE INTO cb_pesquisa_usuarios (idPesquisa, idUsuario)
                        SELECT ?, idusuarios FROM cb_usuarios
                        WHERE idusuarios = ? AND ativo = 1 AND LOWER(COALESCE(cargo, '')) = 'pesquisador'
                    ");
                    foreach ($usuariosSel as $uId) {
                        $uId = (int)$uId;
                        if ($uId > 0) $stmtUsu->execute([$novoIdPesquisa, $uId]);
                    }
                }

                $supervisoresSel = isset($_POST['supervisores']) && is_array($_POST['supervisores']) ? $_POST['supervisores'] : [];
                if (!empty($supervisoresSel)) {
                    $stmtSup = $pdo->prepare("
                        INSERT IGNORE INTO cb_pesquisa_supervisores (idPesquisa, idUsuario)
                        SELECT ?, idusuarios FROM cb_usuarios
                        WHERE idusuarios = ? AND ativo = 1 AND (acesso = 4 OR LOWER(COALESCE(cargo, '')) = 'supervisor')
                    ");
                    foreach ($supervisoresSel as $sId) {
                        $sId = (int)$sId;
                        if ($sId > 0) $stmtSup->execute([$novoIdPesquisa, $sId]);
                    }
                }

                $visualizadoresSel = isset($_POST['visualizadores']) && is_array($_POST['visualizadores']) ? $_POST['visualizadores'] : [];
                if (!empty($visualizadoresSel)) {
                    $stmtVis = $pdo->prepare("
                        INSERT IGNORE INTO cb_pesquisa_visualizadores (idPesquisa, idUsuario)
                        SELECT ?, idusuarios FROM cb_usuarios
                        WHERE idusuarios = ? AND ativo = 1 AND (acesso = 3 OR LOWER(COALESCE(cargo, '')) IN ('visualizador', 'observador'))
                    ");
                    foreach ($visualizadoresSel as $vIdVis) {
                        $vIdVis = (int)$vIdVis;
                        if ($vIdVis > 0) $stmtVis->execute([$novoIdPesquisa, $vIdVis]);
                    }
                }

                if (!empty($veiculosSel)) {
                    $vTableGer = cbGetVeiculoTable($pdo);
                    $stmtPrefGer = $pdo->prepare("SELECT prefixo FROM `$vTableGer` WHERE idVeiculo = ? LIMIT 1");
                    $stmtVeicPesq = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_veiculos (idPesquisa, idVeiculo) VALUES (?, ?)");
                    foreach ($veiculosSel as $vIdGer) {
                        if ($vIdGer > 0) {
                            try {
                                $stmtPrefGer->execute([$vIdGer]);
                                $prefValGer = $stmtPrefGer->fetchColumn();
                                if ($prefValGer && veiculoCorrespondeTipoTransporte($prefValGer, $tipoTransporte)) {
                                    $stmtVeicPesq->execute([$novoIdPesquisa, $vIdGer]);
                                }
                            } catch (\Exception $exVPesq) {}
                        }
                    }
                }

                if ($isAjax) {
                    echo json_encode(['success' => true, 'message' => 'Pesquisa criada com sucesso!', 'idPesquisa' => $novoIdPesquisa]);
                    exit;
                }
                $mensagemSucesso = "Pesquisa criada com sucesso!";
            }
        }

        // -------------------------------------------------------------
        // AÇÃO 0.2: FINALIZAR PESQUISA (EXCLUSIVO PARA GERENTE CRIADOR OU ADMIN)
        // -------------------------------------------------------------
        elseif ($action === 'finalizar_pesquisa_gerente') {
            $idPesqFin = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : (!empty($_POST['idContagem']) ? (int)$_POST['idContagem'] : 0);
            if ($idPesqFin > 0) {
                $stmtChkP = $pdo->prepare("SELECT idPesquisa, idGerente FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
                $stmtChkP->execute([$idPesqFin]);
                $pRow = $stmtChkP->fetch();

                if (!$isAdmin && (!$pRow || (int)$pRow['idGerente'] !== $usuarioId)) {
                    if ($isAjax) {
                        echo json_encode(['success' => false, 'message' => 'Permissão negada: apenas o gerente responsável ou um administrador pode finalizar esta pesquisa.']);
                        exit;
                    }
                    $mensagemErro = "Apenas o gerente da pesquisa pode finalizá-la.";
                } else {
                    $stmtFin = $pdo->prepare("UPDATE cb_pesquisa SET status = 'concluida', dataFim = NOW() WHERE idPesquisa = ?");
                    $stmtFin->execute([$idPesqFin]);

                    $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idPesquisa = ? AND status = 'ativa'")->execute([$idPesqFin]);
                    $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idPesquisa = ?")->execute([$idPesqFin]);

                    if ($isAjax) {
                        echo json_encode(['success' => true, 'message' => 'Pesquisa finalizada com sucesso!']);
                        exit;
                    }
                    $mensagemSucesso = "Pesquisa finalizada com sucesso!";
                }
            }
        }

        // -------------------------------------------------------------
        // AÇÃO 0.3: ENCERRAR SOMENTE A PESQUISA DO PESQUISADOR (SEM FINALIZAR A PESQUISA GERAL)
        // -------------------------------------------------------------
        elseif ($action === 'sair_sessao_contagem') {
            $ultimaAtiva = null;
            try {
                $stmtUlt = $pdo->prepare("
                    SELECT pp.idPesquisaPesquisador, pp.idPesquisa, p.nome as pesquisaNome, p.status as pesquisaStatus
                    FROM cb_pesquisa_pesquisador pp
                    LEFT JOIN cb_pesquisa p ON pp.idPesquisa = p.idPesquisa
                    WHERE pp.idUsuario = ? AND pp.status = 'ativa'
                    ORDER BY pp.idPesquisaPesquisador DESC LIMIT 1
                ");
                $stmtUlt->execute([$usuarioId]);
                $ultimaAtiva = $stmtUlt->fetch();
            } catch (\Exception $exUlt) {}

            $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idUsuario = ? AND status = 'ativa'")->execute([$usuarioId]);
            $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idUsuario = ?")->execute([$usuarioId]);

            if ($ultimaAtiva && ($ultimaAtiva['pesquisaStatus'] ?? '') === 'em_andamento') {
                $sessaoRecemEncerrada = [
                    'idPesquisaPesquisador' => (int)$ultimaAtiva['idPesquisaPesquisador'],
                    'idPesquisa' => (int)$ultimaAtiva['idPesquisa'],
                    'nome' => (string)($ultimaAtiva['pesquisaNome'] ?? ('Pesquisa #' . $ultimaAtiva['idPesquisa']))
                ];
            }

            if ($isAjax) {
                echo json_encode(['success' => true, 'message' => 'Sua pesquisa de contagem foi encerrada com sucesso. A pesquisa geral continua em andamento.']);
                exit;
            }
            $mensagemSucesso = "Sua pesquisa de contagem foi encerrada! A pesquisa geral continua ativa para os demais pesquisadores e você pode voltar para ela quando quiser.";
        }

        // -------------------------------------------------------------
        // AÇÃO 0.4: VOLTAR PARA A PESQUISA ANTERIORMENTE ENCERRADA PELO PESQUISADOR
        // -------------------------------------------------------------
        elseif ($action === 'retomar_pesquisa_encerrada') {
            if ($isGerente && !$isAdmin) {
                $msgBloqueio = 'Gerentes apenas criam e gerenciam pesquisas de campo, não realizam contagens.';
                if ($isAjax) {
                    echo json_encode(['success' => false, 'message' => $msgBloqueio]);
                    exit;
                }
                throw new Exception($msgBloqueio);
            }
            $idPPAnterior = !empty($_POST['idPesquisaPesquisador']) ? (int)$_POST['idPesquisaPesquisador'] : 0;
            if ($idPPAnterior <= 0) {
                throw new Exception("Sessão anterior não encontrada para retorno.");
            }
            $stmtAnt = $pdo->prepare("SELECT * FROM cb_pesquisa_pesquisador WHERE idPesquisaPesquisador = ? AND idUsuario = ? LIMIT 1");
            $stmtAnt->execute([$idPPAnterior, $usuarioId]);
            $sessAnt = $stmtAnt->fetch();
            if (!$sessAnt) {
                throw new Exception("Sessão anterior não encontrada para este pesquisador.");
            }

            $idPesquisa = (int)$sessAnt['idPesquisa'];
            $stmtPesqMestre = $pdo->prepare("SELECT * FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
            $stmtPesqMestre->execute([$idPesquisa]);
            $pesqMestre = $stmtPesqMestre->fetch();
            if (!$pesqMestre || $pesqMestre['status'] !== 'em_andamento') {
                throw new Exception("Esta pesquisa já foi encerrada pelo gerente e não está mais em andamento.");
            }

            $temPermissao = ($isAdmin || (int)$pesqMestre['idGerente'] === $usuarioId);
            if (!$temPermissao) {
                $stmtPerm = $pdo->prepare("SELECT 1 FROM cb_pesquisa_usuarios WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                $stmtPerm->execute([$idPesquisa, $usuarioId]);
                if ($stmtPerm->fetchColumn()) {
                    $temPermissao = true;
                }
            }
            if (!$temPermissao) {
                throw new Exception("Você não tem autorização para retornar a esta pesquisa.");
            }

            $veicArray = [];
            try {
                $stmtPV = $pdo->prepare("SELECT idVeiculo FROM cb_pesquisa_veiculos WHERE idPesquisa = ?");
                $stmtPV->execute([$idPesquisa]);
                $veicsPesq = $stmtPV->fetchAll(PDO::FETCH_COLUMN);
                if (is_array($veicsPesq)) {
                    foreach ($veicsPesq as $vpId) {
                        $vpId = (int)$vpId;
                        if ($vpId > 0 && !in_array($vpId, $veicArray)) {
                            $veicArray[] = $vpId;
                        }
                    }
                }
            } catch (\Exception $exPV) {}
            $tipoTransporteRet = !empty($pesqMestre['tipoTransporte']) ? $pesqMestre['tipoTransporte'] : '';
            if (!empty($veicArray) && !empty($tipoTransporteRet)) {
                $vTable = cbGetVeiculoTable($pdo);
                $veicValidos = [];
                foreach ($veicArray as $chkId) {
                    $stmtPref = $pdo->prepare("SELECT prefixo FROM `$vTable` WHERE idVeiculo = ? LIMIT 1");
                    $stmtPref->execute([$chkId]);
                    $prefVal = $stmtPref->fetchColumn();
                    if ($prefVal && veiculoCorrespondeTipoTransporte($prefVal, $tipoTransporteRet)) {
                        $veicValidos[] = $chkId;
                    }
                }
                $veicArray = $veicValidos;
            }
            $idVeiculoFinal = (count($veicArray) === 1) ? $veicArray[0] : null;

            $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idUsuario = ? AND status = 'ativa'")->execute([$usuarioId]);

            $stmtNovaSess = $pdo->prepare("
                INSERT INTO cb_pesquisa_pesquisador
                    (idPesquisa, idUsuario, idLinha, idLocal, idVeiculo, viagem, tipoOperacao, tipoContagem, condTempo, turno, totalPassageiros, status, dataInicio)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'ativa', NOW())
            ");
            $stmtNovaSess->execute([
                $idPesquisa,
                $usuarioId,
                !empty($sessAnt['idLinha']) ? (int)$sessAnt['idLinha'] : null,
                !empty($sessAnt['idLocal']) ? (int)$sessAnt['idLocal'] : null,
                $idVeiculoFinal,
                $sessAnt['viagem'],
                $sessAnt['tipoOperacao'],
                $sessAnt['tipoContagem'],
                $sessAnt['condTempo'],
                $sessAnt['turno']
            ]);
            $novoIdPP = (int)$pdo->lastInsertId();

            if (!isset($_SESSION['cb_modo_veiculo']) || !is_array($_SESSION['cb_modo_veiculo'])) {
                $_SESSION['cb_modo_veiculo'] = [];
            }
            $_SESSION['cb_modo_veiculo'][$idPesquisa] = !empty($veicArray) ? 'registrar' : 'nao_informado';

            if (!isset($_SESSION['cb_contagem_informada']) || !is_array($_SESSION['cb_contagem_informada'])) {
                $_SESSION['cb_contagem_informada'] = [];
            }
            $_SESSION['cb_contagem_informada'][$idPesquisa] = false;

            if (!empty($veicArray)) {
                $stmtVP = $pdo->prepare("INSERT IGNORE INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                foreach ($veicArray as $vId) {
                    if ($vId > 0) {
                        try { $stmtVP->execute([$idPesquisa, $novoIdPP, $vId]); } catch (\Exception $exVP) {}
                    }
                }
            }

            if ($isAjax) {
                echo json_encode(['success' => true, 'message' => 'Você voltou para a pesquisa com sucesso!', 'idContagem' => $idPesquisa, 'idPesquisaPesquisador' => $novoIdPP]);
                exit;
            }
            $mensagemSucesso = "Você voltou para a pesquisa \"" . ($pesqMestre['nome'] ?? ('Pesquisa #' . $idPesquisa)) . "\" com sucesso!";
        }

        // -------------------------------------------------------------
        // 1. INICIAR CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'iniciar_contagem') {
            if ($isGerente && !$isAdmin) {
                $msgBloqueio = 'Gerentes apenas criam e gerenciam pesquisas de campo, não realizam contagens.';
                if ($isAjax) {
                    echo json_encode(['success' => false, 'message' => $msgBloqueio]);
                    exit;
                }
                throw new Exception($msgBloqueio);
            }
            $idPesquisaSel  = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : 0;
            $idLinha        = !empty($_POST['idLinha']) ? (int)$_POST['idLinha'] : null;
            $idVeiculo      = !empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : null;
            $idLocal        = !empty($_POST['idLocal']) ? (int)$_POST['idLocal'] : null;
            $sentido        = !empty($_POST['sentido']) ? trim($_POST['sentido']) : 'Ida';
            $condTempo      = !empty($_POST['condTempo']) ? trim($_POST['condTempo']) : (!empty($_POST['condicaoTempo']) ? trim($_POST['condicaoTempo']) : 'bom');
            $tipoTransporte = !empty($_POST['tipoTransporte']) ? trim($_POST['tipoTransporte']) : 'stco';
            $tipoContagem   = !empty($_POST['tipoContagem']) ? trim($_POST['tipoContagem']) : 'percentual';
            $tipoOperacao   = !empty($_POST['tipoOperacao']) ? trim($_POST['tipoOperacao']) : 'embarque';
            $turno          = !empty($_POST['turno']) ? trim($_POST['turno']) : 'Matutino';
            $opcaoVeiculo   = !empty($_POST['opcaoVeiculo']) ? trim($_POST['opcaoVeiculo']) : '';
            $veiculosSel    = !empty($_POST['veiculosSelecionados']) ? trim((string)$_POST['veiculosSelecionados']) : '';
            if (empty($veiculosSel) && $idVeiculo) {
                $veiculosSel = (string)$idVeiculo;
            }

            if (in_array(strtolower($tipoOperacao), ['ida', 'volta'])) {
                $sentido = ucfirst(strtolower($tipoOperacao));
            }

            $idPesquisa = $idPesquisaSel;

            if ($idPesquisa > 0) {
                $stmtPesqMestre = $pdo->prepare("SELECT * FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
                $stmtPesqMestre->execute([$idPesquisa]);
                $pesqMestre = $stmtPesqMestre->fetch();

                if (!$pesqMestre || $pesqMestre['status'] !== 'em_andamento') {
                    throw new Exception("A pesquisa selecionada não está ativa ou não foi encontrada.");
                }

                $temPermissao = ($isAdmin || (int)$pesqMestre['idGerente'] === $usuarioId);
                if (!$temPermissao) {
                    $stmtPerm = $pdo->prepare("SELECT 1 FROM cb_pesquisa_usuarios WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                    $stmtPerm->execute([$idPesquisa, $usuarioId]);
                    if ($stmtPerm->fetchColumn()) {
                        $temPermissao = true;
                    }
                }

                if (!$temPermissao) {
                    throw new Exception("Você não tem autorização para realizar contagens nesta pesquisa.");
                }

                if ($idLinha) {
                    $stmtChkL = $pdo->prepare("SELECT COUNT(*) FROM cb_pesquisa_linhas WHERE idPesquisa = ?");
                    $stmtChkL->execute([$idPesquisa]);
                    if ((int)$stmtChkL->fetchColumn() > 0) {
                        $stmtLinValida = $pdo->prepare("SELECT 1 FROM cb_pesquisa_linhas WHERE idPesquisa = ? AND idLinha = ? LIMIT 1");
                        $stmtLinValida->execute([$idPesquisa, $idLinha]);
                        if (!$stmtLinValida->fetchColumn()) {
                            throw new Exception("A linha selecionada não pertence a esta pesquisa.");
                        }
                    }
                }

                if ($idLocal) {
                    $stmtChkLoc = $pdo->prepare("SELECT COUNT(*) FROM cb_pesquisa_locais WHERE idPesquisa = ?");
                    $stmtChkLoc->execute([$idPesquisa]);
                    if ((int)$stmtChkLoc->fetchColumn() > 0) {
                        $stmtLocValida = $pdo->prepare("SELECT 1 FROM cb_pesquisa_locais WHERE idPesquisa = ? AND idLocal = ? LIMIT 1");
                        $stmtLocValida->execute([$idPesquisa, $idLocal]);
                        if (!$stmtLocValida->fetchColumn()) {
                            throw new Exception("O local selecionado não pertence a esta pesquisa.");
                        }
                    }
                }

                if (!empty($pesqMestre['tipoTransporte'])) {
                    $tipoTransporte = $pesqMestre['tipoTransporte'];
                }
                if (!empty($pesqMestre['viagem'])) {
                    $sentido = $pesqMestre['viagem'];
                }
                if (!empty($pesqMestre['modoContagem']) && strtolower(trim((string)$pesqMestre['modoContagem'])) === 'percentual') {
                    $tipoContagem = 'percentual';
                }

                $viagemEnum = (strcasecmp((string)($sentido ?? ''), 'Volta') === 0) ? 'Volta' : 'Ida';
                $tipoContagemEnum = (stripos($tipoContagem, 'perc') !== false) ? 'Percentual' : 'Quantidade';
                $tipoOperacaoEnum = 'Embarque';
                if (stripos($tipoOperacao, 'desemb') !== false) $tipoOperacaoEnum = 'Desembarque';
                elseif (stripos($tipoOperacao, 'ocup') !== false) $tipoOperacaoEnum = 'Ocupação';

                $condTempoEnum = 'Bom';
                if (stripos($condTempo, 'nubl') !== false) $condTempoEnum = 'Nublado';
                elseif (stripos($condTempo, 'leve') !== false) $condTempoEnum = 'Chuva Leve';
                elseif (stripos($condTempo, 'dens') !== false || stripos($condTempo, 'fort') !== false) $condTempoEnum = 'Chuva Densa';

                $veicArray = array_values(array_filter(array_map('intval', explode(',', $veiculosSel))));
                if ($idVeiculo && !in_array((int)$idVeiculo, $veicArray)) {
                    $veicArray[] = (int)$idVeiculo;
                }
                try {
                    $stmtPV = $pdo->prepare("SELECT idVeiculo FROM cb_pesquisa_veiculos WHERE idPesquisa = ?");
                    $stmtPV->execute([$idPesquisa]);
                    $veicsPesq = $stmtPV->fetchAll(PDO::FETCH_COLUMN);
                    if (is_array($veicsPesq)) {
                        foreach ($veicsPesq as $vpId) {
                            $vpId = (int)$vpId;
                            if ($vpId > 0 && !in_array($vpId, $veicArray)) {
                                $veicArray[] = $vpId;
                            }
                        }
                    }
                } catch (\Exception $exPV) {}
                if (!empty($veicArray) && !empty($tipoTransporte)) {
                    $vTable = cbGetVeiculoTable($pdo);
                    $veicValidos = [];
                    foreach ($veicArray as $chkId) {
                        $stmtPref = $pdo->prepare("SELECT prefixo FROM `$vTable` WHERE idVeiculo = ? LIMIT 1");
                        $stmtPref->execute([$chkId]);
                        $prefVal = $stmtPref->fetchColumn();
                        if ($prefVal && veiculoCorrespondeTipoTransporte($prefVal, $tipoTransporte)) {
                            $veicValidos[] = $chkId;
                        }
                    }
                    $veicArray = $veicValidos;
                }
                $idVeiculoFinal = (count($veicArray) === 1) ? $veicArray[0] : null;

                // Encerra eventual sessão anterior em aberto deste pesquisador
                $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idUsuario = ? AND status = 'ativa'")->execute([$usuarioId]);

                $stmtSetSess = $pdo->prepare("
                    INSERT INTO cb_pesquisa_pesquisador 
                        (idPesquisa, idUsuario, idLinha, idLocal, idVeiculo, viagem, tipoOperacao, tipoContagem, condTempo, turno, totalPassageiros, status, dataInicio)
                    VALUES 
                        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'ativa', NOW())
                ");
                $stmtSetSess->execute([
                    $idPesquisa,
                    $usuarioId,
                    $idLinha,
                    $idLocal,
                    $idVeiculoFinal,
                    $viagemEnum,
                    $tipoOperacaoEnum,
                    $tipoContagemEnum,
                    $condTempoEnum,
                    $turno
                ]);
                $novoIdPP = (int)$pdo->lastInsertId();

                if (!isset($_SESSION['cb_modo_veiculo']) || !is_array($_SESSION['cb_modo_veiculo'])) {
                    $_SESSION['cb_modo_veiculo'] = [];
                }
                $_SESSION['cb_modo_veiculo'][$idPesquisa] = (!empty($veicArray) || $opcaoVeiculo === 'registrar') ? 'registrar' : 'nao_informado';

                if (!isset($_SESSION['cb_contagem_informada']) || !is_array($_SESSION['cb_contagem_informada'])) {
                    $_SESSION['cb_contagem_informada'] = [];
                }
                $_SESSION['cb_contagem_informada'][$idPesquisa] = false;

                if (!empty($veicArray)) {
                    $stmtVP = $pdo->prepare("INSERT IGNORE INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                    foreach ($veicArray as $vId) {
                        if ($vId > 0) {
                            try { $stmtVP->execute([$idPesquisa, $novoIdPP, $vId]); } catch (\Exception $exVP) {}
                        }
                    }
                }
            } else {
                throw new Exception("Por favor, selecione uma pesquisa cadastrada para iniciar.");
            }

            if ($isAjax) {
                echo json_encode(['success' => true, 'message' => 'Contagem iniciada com sucesso!', 'idContagem' => $idPesquisa, 'idPesquisaPesquisador' => $novoIdPP]);
                exit;
            }
            $mensagemSucesso = "Contagem iniciada com sucesso!";
        }

        // -------------------------------------------------------------
        // 2. INCREMENTAR CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'incrementar') {
            $idContagem    = (int)$_POST['idContagem'];
            $qtd           = isset($_POST['qtd']) ? (int)$_POST['qtd'] : -1;
            $modo          = isset($_POST['modo']) ? trim($_POST['modo']) : '';
            $idVeiculoAlvo = !empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : 0;

            if ($qtd >= 0 && $idContagem > 0) {
                $contagemAtiva = cbObterSessaoUsuario($pdo, $usuarioId, $idContagem);

                if ($contagemAtiva) {
                    $isPercentual = (stripos($contagemAtiva['tipoContagem'], 'perc') !== false || $modo === 'substituir');

                    if ($isPercentual) {
                        $novoTotal = $qtd;
                    } else {
                        $novoTotal = (int)$contagemAtiva['totalPassageiros'] + ($qtd > 0 ? $qtd : 0);
                    }

                    $idPP = (int)$contagemAtiva['idPesquisaPesquisador'];
                    $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET totalPassageiros = ? WHERE idPesquisaPesquisador = ?")->execute([$novoTotal, $idPP]);

                    if (!isset($_SESSION['cb_contagem_informada']) || !is_array($_SESSION['cb_contagem_informada'])) {
                        $_SESSION['cb_contagem_informada'] = [];
                    }
                    $_SESSION['cb_contagem_informada'][$idContagem] = true;

                    $veicIdContar = ($idVeiculoAlvo > 0) ? $idVeiculoAlvo : (int)$contagemAtiva['idVeiculo'];
                    if ($idVeiculoAlvo > 0 && $idVeiculoAlvo != (int)$contagemAtiva['idVeiculo']) {
                        $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET idVeiculo = ? WHERE idPesquisaPesquisador = ?")->execute([$idVeiculoAlvo, $idPP]);
                    }

                    if ($veicIdContar > 0) {
                        $stmtVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                        $stmtVP->execute([$idPP, $veicIdContar]);
                        $idVP = $stmtVP->fetchColumn();
                        if (!$idVP) {
                            try {
                                $stmtInsVP = $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                                $stmtInsVP->execute([$idContagem, $idPP, $veicIdContar]);
                            } catch (\Exception $exInsVP) {}
                        }
                    }

                    if ($isAjax) {
                        $logs = cbFetchLogsSessao($pdo, $idPP, 10);

                        echo json_encode([
                            'success' => true, 
                            'total' => $novoTotal, 
                            'logs' => $logs
                        ]);
                        exit;
                    }
                }
            }
        }

        // -------------------------------------------------------------
        // 3. CORRIGIR / ABATER CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'corrigir') {
            $idContagem    = (int)$_POST['idContagem'];
            $qtdSubtrair   = (int)$_POST['qtd_subtrair'];
            $justificativa = trim($_POST['justificativa']);

            if ($idContagem > 0 && $qtdSubtrair > 0) {
                if (empty($justificativa) || strlen($justificativa) < 3) {
                    if ($isAjax) {
                        echo json_encode(['success' => false, 'message' => 'Por favor, informe uma justificativa válida para a correção.']);
                        exit;
                    }
                    $mensagemErro = "A justificativa da correção é obrigatória!";
                } else {
                    $contagemAtiva = cbObterSessaoUsuario($pdo, $usuarioId, $idContagem);

                    if ($contagemAtiva) {
                        $qtdNegativa = -abs($qtdSubtrair);
                        $idPP = (int)$contagemAtiva['idPesquisaPesquisador'];

                        $idVP = null;
                        if (!empty($contagemAtiva['idVeiculo'])) {
                            $stmtVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                            $stmtVP->execute([$idPP, $contagemAtiva['idVeiculo']]);
                            $idVP = $stmtVP->fetchColumn();
                            if (!$idVP) {
                                $stmtInsVP = $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                                $stmtInsVP->execute([$idContagem, $idPP, $contagemAtiva['idVeiculo']]);
                                $idVP = $pdo->lastInsertId();
                            }
                        }

                        $stmtReg = $pdo->prepare("INSERT INTO cb_contagem (idPesquisaPesquisador, idVeiculoPesquisado, quantidade, justificativa, dataHora) VALUES (?, ?, ?, ?, NOW())");
                        $stmtReg->execute([
                            $idPP,
                            $idVP,
                            $qtdNegativa,
                            $justificativa
                        ]);

                        $novoTotal = max(0, (int)$contagemAtiva['totalPassageiros'] - $qtdSubtrair);
                        $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET totalPassageiros = ? WHERE idPesquisaPesquisador = ?")->execute([$novoTotal, $idPP]);

                        if ($isAjax) {
                            $logs = cbFetchLogsSessao($pdo, $idPP, 10);

                            echo json_encode([
                                'success' => true, 
                                'total' => $novoTotal, 
                                'logs' => $logs
                            ]);
                            exit;
                        }
                    }
                }
            }
        }

        // -------------------------------------------------------------
        // 4. FINALIZAR CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'finalizar_contagem') {
            $idContagem = (int)$_POST['idContagem'];
            if ($idContagem > 0) {
                $stmtPesq = $pdo->prepare("SELECT idGerente FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
                $stmtPesq->execute([$idContagem]);
                $pesqRow = $stmtPesq->fetch();

                $podeFinalizarGlobal = ($isAdmin || ($pesqRow && (int)$pesqRow['idGerente'] === $usuarioId));

                if ($podeFinalizarGlobal) {
                    $stmtFin = $pdo->prepare("UPDATE cb_pesquisa SET status = 'concluida', dataFim = NOW() WHERE idPesquisa = ?");
                    $stmtFin->execute([$idContagem]);
                    $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idPesquisa = ? AND status = 'ativa'")->execute([$idContagem]);
                    $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idPesquisa = ?")->execute([$idContagem]);
                    if ($isAjax) {
                        echo json_encode(['success' => true, 'message' => 'Pesquisa finalizada com sucesso!']);
                        exit;
                    }
                    $mensagemSucesso = "Pesquisa finalizada com sucesso!";
                } else {
                    $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idUsuario = ? AND status = 'ativa'")->execute([$usuarioId]);
                    $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idUsuario = ?")->execute([$usuarioId]);
                    if ($isAjax) {
                        echo json_encode(['success' => true, 'message' => 'Sessão encerrada com sucesso!']);
                        exit;
                    }
                    $mensagemSucesso = "Sessão encerrada com sucesso!";
                }
            }
        }

        // -------------------------------------------------------------
        // 5. ALTERAR LINHA / VEÍCULO / TURNO DA SESSÃO ATIVA
        // -------------------------------------------------------------
        elseif ($action === 'alterar_linha_veiculo') {
            $idContagem  = (int)$_POST['idContagem'];
            $novaLinha   = !empty($_POST['novaLinha']) ? (int)$_POST['novaLinha'] : null;
            $novoVeiculo = !empty($_POST['novoVeiculo']) ? (int)$_POST['novoVeiculo'] : (!empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : null);
            $novoTurno   = !empty($_POST['novoTurno']) ? trim($_POST['novoTurno']) : (!empty($_POST['turno']) ? trim($_POST['turno']) : null);
            $novoTempo   = !empty($_POST['novoTempo']) ? trim($_POST['novoTempo']) : (!empty($_POST['condTempo']) ? trim($_POST['condTempo']) : null);

            if ($idContagem > 0) {
                $cRow = cbObterSessaoUsuario($pdo, $usuarioId, $idContagem);

                if ($cRow) {
                    $idPP       = (int)$cRow['idPesquisaPesquisador'];
                    $oldLinha   = !empty($cRow['idLinha']) ? (int)$cRow['idLinha'] : null;
                    $oldVeiculo = !empty($cRow['idVeiculo']) ? (int)$cRow['idVeiculo'] : null;
                    $oldTurno   = !empty($cRow['turno']) ? (string)$cRow['turno'] : 'Matutino';
                    $oldTempo   = !empty($cRow['condTempo']) ? (string)$cRow['condTempo'] : 'Bom';

                    if ($novaLinha === null) $novaLinha = $oldLinha;
                    if ($novoTurno === null) $novoTurno = $oldTurno;
                    if ($novoTempo === null) $novoTempo = $oldTempo;

                    $mudouLinha   = ($novaLinha !== $oldLinha);
                    $mudouVeiculo = ($novoVeiculo !== null && $novoVeiculo !== $oldVeiculo);
                    $mudouTurno   = ($novoTurno !== $oldTurno);
                    $mudouTempo   = ($novoTempo !== $oldTempo);

                    if ($mudouLinha && $novaLinha > 0) {
                        $idPesqSess = (int)($cRow['idPesquisa'] ?? $idContagem);
                        $stmtChkPL = $pdo->prepare("SELECT COUNT(*) FROM cb_pesquisa_linhas WHERE idPesquisa = ?");
                        $stmtChkPL->execute([$idPesqSess]);
                        if ((int)$stmtChkPL->fetchColumn() > 0) {
                            $stmtValPL = $pdo->prepare("SELECT 1 FROM cb_pesquisa_linhas WHERE idPesquisa = ? AND idLinha = ? LIMIT 1");
                            $stmtValPL->execute([$idPesqSess, $novaLinha]);
                            if (!$stmtValPL->fetchColumn()) {
                                if ($isAjax) { echo json_encode(['success' => false, 'message' => 'A linha selecionada não pertence a esta pesquisa.']); exit; }
                                throw new Exception('A linha selecionada não pertence a esta pesquisa.');
                            }
                        }
                    }

                    if (!$mudouLinha && !$mudouVeiculo && !$mudouTurno && !$mudouTempo) {
                        $apenasSelecionarVeic = ($novoVeiculo !== null && $novoVeiculo === $oldVeiculo && !isset($_POST['idLinha']) && !isset($_POST['novaLinha']) && !isset($_POST['turno']) && !isset($_POST['novoTurno']));
                        if ($apenasSelecionarVeic) {
                            $vTableSel = cbGetVeiculoTable($pdo);
                            $stmtVeicSel = $pdo->prepare("SELECT prefixo, placa FROM `$vTableSel` WHERE idVeiculo = ?");
                            $stmtVeicSel->execute([$novoVeiculo]);
                            $veicSelInfo = $stmtVeicSel->fetch();
                            $veicSelText = $veicSelInfo ? (function_exists('formatarNumeroVeiculo') ? formatarNumeroVeiculo($veicSelInfo['prefixo']) : $veicSelInfo['prefixo']) : '';
                            if ($isAjax) {
                                echo json_encode([
                                    'success' => true,
                                    'message' => 'Veículo selecionado!',
                                    'veiculoPrefixo' => $veicSelInfo ? $veicSelInfo['prefixo'] : '',
                                    'veiculoPlaca' => $veicSelInfo ? $veicSelInfo['placa'] : '',
                                    'veiculoText' => $veicSelText
                                ]);
                                exit;
                            }
                        }
                        if ($isAjax) {
                            echo json_encode(['success' => false, 'message' => 'Nenhuma alteração foi realizada.']);
                            exit;
                        }
                    } else {
                        $veiculoFinal = ($novoVeiculo !== null) ? $novoVeiculo : $oldVeiculo;
                        $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET idLinha = ?, idVeiculo = ?, turno = ?, condTempo = ? WHERE idPesquisaPesquisador = ?")
                            ->execute([$novaLinha, $veiculoFinal, $novoTurno, $novoTempo, $idPP]);

                        if ($mudouVeiculo && $novoVeiculo > 0) {
                            $stmtChkVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                            $stmtChkVP->execute([$idPP, $novoVeiculo]);
                            if (!$stmtChkVP->fetchColumn()) {
                                $stmtInsVP = $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                                $stmtInsVP->execute([$idContagem, $idPP, $novoVeiculo]);
                            }
                        }

                        $stmtLinhaInfo = $pdo->prepare("SELECT numero, descricao FROM cb_linha WHERE idLinha = ?");
                        $stmtLinhaInfo->execute([$novaLinha]);
                        $linhaInfo = $stmtLinhaInfo->fetch();

                        $vTable = cbGetVeiculoTable($pdo);
                        $stmtVeicInfo = $pdo->prepare("SELECT prefixo, placa FROM `$vTable` WHERE idVeiculo = ?");
                        $stmtVeicInfo->execute([$veiculoFinal]);
                        $veicInfo = $stmtVeicInfo->fetch();
                        $veicText = $veicInfo ? (function_exists('formatarNumeroVeiculo') ? formatarNumeroVeiculo($veicInfo['prefixo']) : $veicInfo['prefixo']) : '';

                        if ($isAjax) {
                            echo json_encode([
                                'success' => true,
                                'message' => 'Dados da sessão atualizados com sucesso!',
                                'linhaNumero' => $linhaInfo ? $linhaInfo['numero'] : '',
                                'linhaDescricao' => $linhaInfo ? $linhaInfo['descricao'] : '',
                                'linhaText' => $linhaInfo ? ($linhaInfo['numero'] ?: ('Linha #' . $novaLinha)) : '',
                                'veiculoPrefixo' => $veicInfo ? $veicInfo['prefixo'] : '',
                                'veiculoPlaca' => $veicInfo ? $veicInfo['placa'] : '',
                                'veiculoText' => $veicText,
                                'turno' => $novoTurno,
                                'turnoText' => $novoTurno,
                                'condTempo' => $novoTempo
                            ]);
                            exit;
                        }
                        $mensagemSucesso = "Dados da contagem atualizados com sucesso!";
                    }
                }
            }
        }

        // -------------------------------------------------------------
        // 6. ATUALIZAR VEÍCULOS SELECIONADOS NA SESSÃO ATIVA
        // -------------------------------------------------------------
        elseif ($action === 'atualizar_veiculos_sessao') {
            $idContagem  = (int)$_POST['idContagem'];
            $veiculosSel = isset($_POST['veiculosSelecionados']) ? trim((string)$_POST['veiculosSelecionados']) : '';

            if ($idContagem > 0) {
                $cRowSess = cbObterSessaoUsuario($pdo, $usuarioId, $idContagem);
                $idPP = $cRowSess ? (int)$cRowSess['idPesquisaPesquisador'] : 0;
                $idsArr = array_values(array_filter(array_unique(array_map('intval', explode(',', $veiculosSel)))));

                $stmtSessT = $pdo->prepare("SELECT tipoTransporte FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
                $stmtSessT->execute([$idContagem]);
                $sessTipoT = $stmtSessT->fetchColumn();
                if (!empty($idsArr) && !empty($sessTipoT)) {
                    $vTable = cbGetVeiculoTable($pdo);
                    $idsValidos = [];
                    foreach ($idsArr as $chkId) {
                        $stmtPrefS = $pdo->prepare("SELECT prefixo FROM `$vTable` WHERE idVeiculo = ? LIMIT 1");
                        $stmtPrefS->execute([$chkId]);
                        $prefValS = $stmtPrefS->fetchColumn();
                        if ($prefValS && veiculoCorrespondeTipoTransporte($prefValS, $sessTipoT)) {
                            $idsValidos[] = $chkId;
                        }
                    }
                    $idsArr = $idsValidos;
                }

                if (cbIsModoNaoInformado($idContagem) && count($idsArr) > 1) {
                    if ($isAjax) {
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode([
                            'success' => false,
                            'message' => 'Apenas um veículo pode ser registrado por vez. Apague ou salve uma contagem com o veículo já registrado.'
                        ]);
                        exit;
                    }
                    header("Location: ?idContagem=" . $idContagem);
                    exit;
                }

                if ($idPP > 0) {
                    try {
                        if (!empty($idsArr)) {
                            $notInClause = implode(',', array_fill(0, count($idsArr), '?'));
                            $stmtDelVP = $pdo->prepare("DELETE vp FROM cb_veiculoPesquisado vp WHERE vp.idPesquisaPesquisador = ? AND vp.idVeiculo NOT IN ($notInClause) AND NOT EXISTS (SELECT 1 FROM cb_contagem ct WHERE ct.idVeiculoPesquisado = vp.idVeiculoPesquisado)");
                            $stmtDelVP->execute(array_merge([$idPP], $idsArr));
                        } else {
                            $pdo->prepare("DELETE vp FROM cb_veiculoPesquisado vp WHERE vp.idPesquisaPesquisador = ? AND NOT EXISTS (SELECT 1 FROM cb_contagem ct WHERE ct.idVeiculoPesquisado = vp.idVeiculoPesquisado)")->execute([$idPP]);
                        }
                    } catch (\Exception $exDelVP) {
                        error_log("Erro ao remover veículos não vinculados: " . $exDelVP->getMessage());
                    }

                    if (!empty($idsArr)) {
                        $stmtChkVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                        $stmtInsVP = $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                        foreach ($idsArr as $vId) {
                            try {
                                $stmtChkVP->execute([$idPP, $vId]);
                                if (!$stmtChkVP->fetchColumn()) {
                                    $stmtInsVP->execute([$idContagem, $idPP, $vId]);
                                }
                            } catch (\Exception $exVP) {}
                        }
                    }

                    if (count($idsArr) === 1) {
                        $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET idVeiculo = ? WHERE idPesquisaPesquisador = ?")->execute([$idsArr[0], $idPP]);
                    } elseif (count($idsArr) > 1) {
                        $currV = $cRowSess ? (int)$cRowSess['idVeiculo'] : 0;
                        if ($currV && !in_array($currV, $idsArr)) {
                            $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET idVeiculo = NULL WHERE idPesquisaPesquisador = ?")->execute([$idPP]);
                        }
                    } else {
                        $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET idVeiculo = NULL WHERE idPesquisaPesquisador = ?")->execute([$idPP]);
                    }
                }

                $veiculosDados = [];
                if (!empty($idsArr)) {
                    $vTable = cbGetVeiculoTable($pdo);
                    $inClause = implode(',', array_fill(0, count($idsArr), '?'));
                    $stmtVList = $pdo->prepare("SELECT idVeiculo, prefixo, placa FROM `$vTable` WHERE idVeiculo IN ($inClause) ORDER BY prefixo");
                    $stmtVList->execute($idsArr);
                    $veiculosDados = $stmtVList->fetchAll();
                }

                if ($isAjax) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'success' => true,
                        'message' => 'Veículos da sessão atualizados com sucesso!',
                        'veiculos' => $veiculosDados,
                        'totalVeiculos' => count($veiculosDados)
                    ]);
                    exit;
                }
                $mensagemSucesso = "Veículos atualizados com sucesso!";
            }
        }

        // -------------------------------------------------------------
        // 7. CADASTRAR VEÍCULO RÁPIDO NA CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'cadastrar_veiculo_contagem') {
            $prefixoRaw = isset($_POST['prefixo']) ? trim($_POST['prefixo']) : '';
            $placaRaw   = isset($_POST['placa']) ? trim($_POST['placa']) : '';
            $idEmpresa  = !empty($_POST['idEmpresa']) ? (int)$_POST['idEmpresa'] : null;

            if ($prefixoRaw === '') {
                echo json_encode(['success' => false, 'message' => 'Informe o número do prefixo.']);
                exit;
            }

            $vTable = cbGetVeiculoTable($pdo);
            $placaFinal = strtoupper($placaRaw);
            if ($placaFinal !== '') {
                $limpoPlaca = preg_replace('/[^A-Za-z0-9]/', '', $placaFinal);
                if (strlen($limpoPlaca) === 7 && preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $limpoPlaca)) {
                    $placaFinal = substr($limpoPlaca, 0, 3) . '-' . substr($limpoPlaca, 3);
                }
            }

            $stmtBusca = $pdo->prepare("SELECT idVeiculo, prefixo, placa, idEmpresa FROM `$vTable` WHERE prefixo = ? LIMIT 1");
            $stmtBusca->execute([$prefixoRaw]);
            $veicExistente = $stmtBusca->fetch();

            if ($veicExistente) {
                if ($placaFinal !== '' && empty($veicExistente['placa'])) {
                    $pdo->prepare("UPDATE `$vTable` SET placa = ? WHERE idVeiculo = ?")->execute([$placaFinal, $veicExistente['idVeiculo']]);
                    $veicExistente['placa'] = $placaFinal;
                }
                echo json_encode([
                    'success' => true,
                    'message' => 'Veículo localizado!',
                    'veiculo' => $veicExistente
                ]);
                exit;
            } else {
                $stmtInsV = $pdo->prepare("INSERT INTO `$vTable` (prefixo, placa, idEmpresa, ativo) VALUES (?, ?, ?, 1)");
                $stmtInsV->execute([$prefixoRaw, $placaFinal ?: null, $idEmpresa]);
                $novoId = (int)$pdo->lastInsertId();

                echo json_encode([
                    'success' => true,
                    'message' => 'Novo veículo cadastrado com sucesso!',
                    'veiculo' => [
                        'idVeiculo' => $novoId,
                        'prefixo'   => $prefixoRaw,
                        'placa'     => $placaFinal,
                        'idEmpresa' => $idEmpresa
                    ]
                ]);
                exit;
            }
        }

        // -------------------------------------------------------------
        // 8. ALTERAR TURNO DO HISTÓRICO
        // -------------------------------------------------------------
        elseif ($action === 'alterar_turno_historico') {
            $idPesquisa = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : 0;
            $novoTurno  = !empty($_POST['novoTurno']) ? trim($_POST['novoTurno']) : '';

            $turnosValidos = ['Matutino', 'Vespertino', 'Noturno'];
            if ($idPesquisa > 0 && in_array($novoTurno, $turnosValidos)) {
                if ($canViewAllContagens) {
                    $stmtUpdTurno = $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET turno = ? WHERE idPesquisa = ?");
                    $stmtUpdTurno->execute([$novoTurno, $idPesquisa]);
                } else {
                    $stmtUpdTurno = $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET turno = ? WHERE idPesquisa = ? AND idUsuario = ?");
                    $stmtUpdTurno->execute([$novoTurno, $idPesquisa, $usuarioId]);
                }

                if ($isAjax) {
                    echo json_encode(['success' => true, 'message' => 'Turno atualizado com sucesso!', 'novoTurno' => $novoTurno]);
                    exit;
                }
                $mensagemSucesso = "Turno atualizado com sucesso!";
            } else {
                if ($isAjax) {
                    echo json_encode(['success' => false, 'message' => 'Turno ou pesquisa inválida.']);
                    exit;
                }
            }
        }

        // -------------------------------------------------------------
        // 9. SALVAR CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'salvar_contagem') {
            $idContagem    = (int)$_POST['idContagem'];
            $idVeiculoPost = !empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : 0;
            $observacao    = isset($_POST['observacao']) ? trim($_POST['observacao']) : null;

            if ($idContagem > 0) {
                $cData = cbObterSessaoUsuario($pdo, $usuarioId, $idContagem);

                if ($cData) {
                    $idPP = (int)$cData['idPesquisaPesquisador'];

                    if ($idVeiculoPost > 0 && $idVeiculoPost != (int)$cData['idVeiculo']) {
                        $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET idVeiculo = ? WHERE idPesquisaPesquisador = ?")->execute([$idVeiculoPost, $idPP]);
                        $cData['idVeiculo'] = $idVeiculoPost;
                    }

                    $idVeicSalvar = !empty($cData['idVeiculo']) ? (int)$cData['idVeiculo'] : 0;
                    $idVPSalvar = null;

                    if ($idVeicSalvar > 0) {
                        $stmtVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                        $stmtVP->execute([$idPP, $idVeicSalvar]);
                        $idVPSalvar = $stmtVP->fetchColumn();
                        if (!$idVPSalvar) {
                            try {
                                $stmtInsVP = $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                                $stmtInsVP->execute([$idContagem, $idPP, $idVeicSalvar]);
                                $idVPSalvar = $pdo->lastInsertId();
                            } catch (\Exception $exVP) {}
                        }
                    }

                    $qtdSalvar = (int)$cData['totalPassageiros'];
                    $stmtReg = $pdo->prepare("
                        INSERT INTO cb_contagem 
                            (idPesquisaPesquisador, idVeiculoPesquisado, quantidade, justificativa, dataHora) 
                        VALUES 
                            (?, ?, ?, ?, NOW())
                    ");
                    $stmtReg->execute([
                        $idPP,
                        $idVPSalvar,
                        $qtdSalvar,
                        $observacao
                    ]);

                    $stmtSomaPesq = $pdo->prepare("
                        SELECT COALESCE(SUM(CASE WHEN c.quantidade >= 0 THEN c.quantidade ELSE 0 END), 0)
                        FROM cb_contagem c
                        JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                        WHERE pp.idPesquisa = ?
                    ");
                    $stmtSomaPesq->execute([$idContagem]);
                    $novoTotalAcumuladoPesquisa = (int)$stmtSomaPesq->fetchColumn();

                    $pdo->prepare("UPDATE cb_pesquisa SET totalPassageiros = ? WHERE idPesquisa = ?")->execute([$novoTotalAcumuladoPesquisa, $idContagem]);

                    $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET totalPassageiros = 0, idVeiculo = NULL WHERE idPesquisaPesquisador = ?")->execute([$idPP]);

                    if (isset($_SESSION['cb_contagem_informada'][$idContagem])) {
                        $_SESSION['cb_contagem_informada'][$idContagem] = false;
                    }

                    $logsAtualizados = cbFetchLogsSessao($pdo, $idPP, 15);

                    if ($isAjax) {
                        echo json_encode([
                            'success' => true,
                            'message' => 'Contagem salva com sucesso!',
                            'total'   => 0,
                            'totalPesquisa' => $novoTotalAcumuladoPesquisa,
                            'logs'    => $logsAtualizados
                        ]);
                        exit;
                    }
                    $mensagemSucesso = "Contagem salva com sucesso!";
                }
            }
        }

        // -------------------------------------------------------------
        // 10. CANCELAR CONTAGEM
        // -------------------------------------------------------------
        elseif ($action === 'cancelar_contagem') {
            $idContagem = (int)$_POST['idContagem'];
            if ($idContagem > 0) {
                if ($isAdmin || $isGerente) {
                    $pdo->prepare("DELETE c FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE pp.idPesquisa = ?")->execute([$idContagem]);
                    $pdo->prepare("DELETE FROM cb_veiculoPesquisado WHERE idPesquisa = ?")->execute([$idContagem]);
                    $pdo->prepare("DELETE FROM cb_pesquisa_pesquisador WHERE idPesquisa = ?")->execute([$idContagem]);
                    $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idPesquisa = ?")->execute([$idContagem]);
                    $pdo->prepare("DELETE FROM cb_pesquisa WHERE idPesquisa = ?")->execute([$idContagem]);
                } else {
                    $pdo->prepare("UPDATE cb_pesquisa_pesquisador SET status = 'encerrada', dataFim = NOW() WHERE idUsuario = ? AND status = 'ativa'")->execute([$usuarioId]);
                    $pdo->prepare("DELETE FROM cb_sessao_pesquisador WHERE idUsuario = ?")->execute([$usuarioId]);
                }
                if ($isAjax) {
                    echo json_encode(['success' => true, 'message' => 'Contagem cancelada com sucesso!']);
                    exit;
                }
                $mensagemSucesso = "Contagem cancelada com sucesso!";
            }
        }

        // -------------------------------------------------------------
        // 11. DELETAR REGISTRO ESPECÍFICO DO HISTÓRICO
        // -------------------------------------------------------------
        elseif ($action === 'deletar_registro') {
            $idRegistro = (int)$_POST['idRegistro'];
            if ($idRegistro > 0) {
                $stmtCheckReg = $pdo->prepare("
                    SELECT c.idContagem, c.idPesquisaPesquisador, pp.idPesquisa, c.quantidade, pp.idUsuario as donoPesquisa, p.idGerente
                    FROM cb_contagem c
                    JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                    JOIN cb_pesquisa p ON pp.idPesquisa = p.idPesquisa
                    WHERE c.idContagem = ? LIMIT 1
                ");
                $stmtCheckReg->execute([$idRegistro]);
                $regRow = $stmtCheckReg->fetch();

                if ($regRow) {
                    $podeDeletar = ($isAdmin || (int)$regRow['donoPesquisa'] === $usuarioId || (int)$regRow['idGerente'] === $usuarioId);
                    if ($podeDeletar) {
                        $idPesquisaPai = (int)$regRow['idPesquisa'];
                        $idPPPai = (int)$regRow['idPesquisaPesquisador'];

                        $stmtDel = $pdo->prepare("DELETE FROM cb_contagem WHERE idContagem = ?");
                        $stmtDel->execute([$idRegistro]);

                        $stmtSomaP = $pdo->prepare("
                            SELECT COALESCE(SUM(CASE WHEN c.quantidade >= 0 THEN c.quantidade ELSE 0 END), 0)
                            FROM cb_contagem c
                            JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                            WHERE pp.idPesquisa = ?
                        ");
                        $stmtSomaP->execute([$idPesquisaPai]);
                        $novoTotal = (int)$stmtSomaP->fetchColumn();

                        $pdo->prepare("UPDATE cb_pesquisa SET totalPassageiros = ? WHERE idPesquisa = ?")->execute([$novoTotal, $idPesquisaPai]);

                        if ($isAjax) {
                            $logs = cbFetchLogsSessao($pdo, $idPPPai, 15);

                            echo json_encode([
                                'success' => true,
                                'message' => 'Lançamento removido com sucesso!',
                                'novoTotal' => $novoTotal,
                                'logs' => $logs
                            ]);
                            exit;
                        }
                        $mensagemSucesso = "Lançamento removido com sucesso!";
                    }
                }
            }
        }

        // -------------------------------------------------------------
        // 12. SALVAR OBSERVAÇÃO ESTRUTURADA EM REGISTRO DA SESSÃO ATIVA (AJAX)
        // -------------------------------------------------------------
        elseif ($action === 'salvar_observacao_sessao') {
            $idContagem      = !empty($_POST['idContagem']) ? (int)$_POST['idContagem'] : 0;
            $tipoErro        = isset($_POST['tipoErro']) ? strtolower(trim((string)$_POST['tipoErro'])) : '';
            $novoIdVeiculo   = !empty($_POST['novoIdVeiculo']) ? (int)$_POST['novoIdVeiculo'] : 0;
            $novaQuantidade  = isset($_POST['novaQuantidade']) && $_POST['novaQuantidade'] !== '' ? (int)$_POST['novaQuantidade'] : null;
            $observacaoExtra = trim((string)($_POST['observacao'] ?? ''));

            if ($idContagem <= 0) {
                if ($isAjax) {
                    echo json_encode(['success' => false, 'message' => 'ID do registro inválido.']);
                    exit;
                }
                $mensagemErro = "ID do registro inválido.";
            } else {
                $stmtCheckOwn = $pdo->prepare("
                    SELECT c.idContagem
                    FROM cb_contagem c
                    JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                    WHERE c.idContagem = ? AND pp.idUsuario = ?
                    LIMIT 1
                ");
                $stmtCheckOwn->execute([$idContagem, $usuarioId]);
                if ($stmtCheckOwn->fetchColumn() || $isAdmin) {
                    if (!in_array($tipoErro, ['veiculo', 'quantidade', 'ambos'], true)) {
                        if ($isAjax) {
                            echo json_encode(['success' => false, 'message' => 'Selecione o tipo de erro (Veículo, Quantidade ou Ambos).']);
                            exit;
                        }
                    }
                    if (($tipoErro === 'veiculo' || $tipoErro === 'ambos') && $novoIdVeiculo <= 0) {
                        if ($isAjax) {
                            echo json_encode(['success' => false, 'message' => 'Selecione o veículo correto.']);
                            exit;
                        }
                    }
                    if (($tipoErro === 'quantidade' || $tipoErro === 'ambos') && ($novaQuantidade === null || $novaQuantidade < 0)) {
                        if ($isAjax) {
                            echo json_encode(['success' => false, 'message' => 'Informe a quantidade/ocupação correta.']);
                            exit;
                        }
                    }

                    $partesResumo = [];
                    if ($tipoErro === 'veiculo' || $tipoErro === 'ambos') {
                        $vTblObs = cbGetVeiculoTable($pdo);
                        $stmtVP = $pdo->prepare("SELECT COALESCE(NULLIF(prefixo, 0), placa, CONCAT('#', idVeiculo)) FROM `$vTblObs` WHERE idVeiculo = ? LIMIT 1");
                        $stmtVP->execute([$novoIdVeiculo]);
                        $prefObs = (string)$stmtVP->fetchColumn();
                        $partesResumo[] = 'Veículo -> ' . (function_exists('formatarNumeroVeiculo') ? formatarNumeroVeiculo($prefObs) : $prefObs);
                    }
                    if ($tipoErro === 'quantidade' || $tipoErro === 'ambos') {
                        $partesResumo[] = 'Quantidade -> ' . (int)$novaQuantidade;
                    }
                    $observacaoFinal = 'Solicitação (' . implode(' | ', $partesResumo) . ')';
                    if ($observacaoExtra !== '') {
                        $observacaoFinal .= ' — ' . $observacaoExtra;
                    }

                    $stmtUpdObs = $pdo->prepare("
                        UPDATE cb_contagem
                        SET observacao = ?,
                            observacao_resolvida = 0,
                            obs_tipo_erro = ?,
                            obs_novo_id_veiculo = ?,
                            obs_nova_quantidade = ?,
                            obs_status = 'pendente'
                        WHERE idContagem = ?
                    ");
                    $stmtUpdObs->execute([
                        $observacaoFinal,
                        $tipoErro,
                        ($tipoErro === 'veiculo' || $tipoErro === 'ambos') ? $novoIdVeiculo : null,
                        ($tipoErro === 'quantidade' || $tipoErro === 'ambos') ? $novaQuantidade : null,
                        $idContagem
                    ]);

                    if ($isAjax) {
                        echo json_encode([
                            'success' => true,
                            'message' => 'Solicitação de correção enviada com sucesso!',
                            'idContagem' => $idContagem,
                            'observacao' => $observacaoFinal
                        ]);
                        exit;
                    }
                    $mensagemSucesso = "Solicitação de correção salva com sucesso!";
                } else {
                    if ($isAjax) {
                        echo json_encode(['success' => false, 'message' => 'Sem permissão para editar esta observação.']);
                        exit;
                    }
                }
            }
        }

        // -------------------------------------------------------------
        // 13. EDIÇÃO DE REGISTRO DO DASHBOARD (ADMIN COMPLETO / SUPERVISOR OBSERVAÇÕES)
        // -------------------------------------------------------------
        elseif ($action === 'admin_editar_registro_dashboard') {
            if ($isVisualizador || (!$isAdmin && !$isGerente && !$isSupervisor)) {
                echo json_encode(['success' => false, 'message' => 'Acesso negado: você não tem permissão para editar registros do dashboard.']);
                exit;
            }

            $idContagem          = !empty($_POST['idContagem']) ? (int)$_POST['idContagem'] : 0;
            $idPesquisa          = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : 0;
            $idVeiculoPesquisado = !empty($_POST['idVeiculoPesquisado']) ? (int)$_POST['idVeiculoPesquisado'] : 0;
            $novaOcupacao        = isset($_POST['ocupacao']) ? (int)$_POST['ocupacao'] : 0;
            $novosPassageiros    = isset($_POST['passageiros']) ? (int)$_POST['passageiros'] : 0;
            $novoIdVeiculo       = !empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : 0;
            $novaObservacao      = isset($_POST['observacao']) ? trim((string)$_POST['observacao']) : null;
            $obsResolvidaFlag    = isset($_POST['observacao_resolvida']) ? (int)$_POST['observacao_resolvida'] : 1;

            if ($idContagem <= 0 && $idPesquisa <= 0) {
                echo json_encode(['success' => false, 'message' => 'Nenhum registro selecionado para alteração.']);
                exit;
            }

            if ($isGerente && !$isAdmin) {
                $pesqIdCoordChk = $idPesquisa;
                if ($pesqIdCoordChk <= 0 && $idContagem > 0) {
                    $stmtGetPC = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetPC->execute([$idContagem]);
                    $pesqIdCoordChk = (int)$stmtGetPC->fetchColumn();
                }
                $stmtChkCoordEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa WHERE idPesquisa = ? AND idGerente = ? LIMIT 1");
                $stmtChkCoordEd->execute([$pesqIdCoordChk, $usuarioId]);
                if ($pesqIdCoordChk <= 0 || !$stmtChkCoordEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você só pode editar registros de suas próprias pesquisas.']);
                    exit;
                }
            }

            if ($isSupervisor && !$isAdmin && !$isGerente) {
                $pesqIdChk = $idPesquisa;
                if ($pesqIdChk <= 0 && $idContagem > 0) {
                    $stmtGetP = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetP->execute([$idContagem]);
                    $pesqIdChk = (int)$stmtGetP->fetchColumn();
                }
                $stmtChkSupEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                $stmtChkSupEd->execute([$pesqIdChk, $usuarioId]);
                if ($pesqIdChk <= 0 || !$stmtChkSupEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você não está vinculado a esta pesquisa.']);
                    exit;
                }

                if ($idContagem > 0) {
                    $stmtUpdObs = $pdo->prepare("UPDATE cb_contagem SET observacao = ?, observacao_resolvida = ? WHERE idContagem = ?");
                    $stmtUpdObs->execute([$novaObservacao ?? '', $obsResolvidaFlag ? 1 : 0, $idContagem]);
                } elseif ($idPesquisa > 0) {
                    $stmtUpdObs = $pdo->prepare("
                        UPDATE cb_contagem c
                        JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                        SET c.observacao = ?, c.observacao_resolvida = ?
                        WHERE pp.idPesquisa = ?
                    ");
                    $stmtUpdObs->execute([$novaObservacao ?? '', $obsResolvidaFlag ? 1 : 0, $idPesquisa]);
                }

                echo json_encode([
                    'success' => true,
                    'message' => 'Observação atualizada com sucesso!',
                    'supervisorOnlyObs' => true,
                    'idContagem' => $idContagem,
                    'idPesquisa' => $idPesquisa,
                    'novaObservacao' => $novaObservacao ?? '',
                    'observacaoResolvida' => $obsResolvidaFlag ? 1 : 0
                ]);
                exit;
            }

            // Identificar veículo novo e sua empresa associada
            $novaEmpresaNome = 'S/ Empresa';
            $novoIdEmpresa = null;
            $novoPrefixo = '';
            if ($novoIdVeiculo > 0) {
                $vTable = cbGetVeiculoTable($pdo);
                $stmtVeicInf = $pdo->prepare("
                    SELECT v.idVeiculo, v.prefixo, v.placa, v.idEmpresa, COALESCE(e.nome, e.nomeEmpresa, 'S/ Empresa') as empresaNome
                    FROM `$vTable` v
                    LEFT JOIN cb_empresa e ON v.idEmpresa = e.idEmpresa
                    WHERE v.idVeiculo = ? LIMIT 1
                ");
                $stmtVeicInf->execute([$novoIdVeiculo]);
                $veicRow = $stmtVeicInf->fetch();
                if ($veicRow) {
                    $novoIdEmpresa = !empty($veicRow['idEmpresa']) ? (int)$veicRow['idEmpresa'] : null;
                    $novaEmpresaNome = $veicRow['empresaNome'];
                    $novoPrefixo = function_exists('formatarNumeroVeiculo') ? formatarNumeroVeiculo($veicRow['prefixo']) : $veicRow['prefixo'];
                }
            }

            // 1. Atualizar na tabela cb_contagem e marcar observacao_resolvida = 1
            if ($idContagem > 0) {
                $stmtUpdC = $pdo->prepare("UPDATE cb_contagem SET quantidade = ?, observacao_resolvida = 1 WHERE idContagem = ?");
                $stmtUpdC->execute([$novosPassageiros, $idContagem]);
            } elseif ($idPesquisa > 0) {
                $stmtUpdC = $pdo->prepare("
                    UPDATE cb_contagem c
                    JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                    SET c.quantidade = ?, c.observacao_resolvida = 1
                    WHERE pp.idPesquisa = ?
                ");
                $stmtUpdC->execute([$novosPassageiros, $idPesquisa]);
            }

            // 2. Se houver idContagem e novo veículo, atualizar cb_veiculoPesquisado exclusivo deste lançamento (sem alterar outros lançamentos do mesmo veículo)
            if ($idContagem > 0 && $novoIdVeiculo > 0) {
                $stmtGetPP = $pdo->prepare("SELECT pp.idPesquisaPesquisador, pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                $stmtGetPP->execute([$idContagem]);
                $ppRowEd = $stmtGetPP->fetch();
                if ($ppRowEd) {
                    $idPPEd = (int)$ppRowEd['idPesquisaPesquisador'];
                    $idPesqEd = (int)$ppRowEd['idPesquisa'];
                    $stmtFindVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                    $stmtFindVP->execute([$idPPEd, $novoIdVeiculo]);
                    $novoIdVP = (int)$stmtFindVP->fetchColumn();
                    if ($novoIdVP <= 0) {
                        $stmtInsVPEd = $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)");
                        $stmtInsVPEd->execute([$idPesqEd, $idPPEd, $novoIdVeiculo]);
                        $novoIdVP = (int)$pdo->lastInsertId();
                    }
                    if ($novoIdVP > 0) {
                        $pdo->prepare("UPDATE cb_contagem SET idVeiculoPesquisado = ? WHERE idContagem = ?")->execute([$novoIdVP, $idContagem]);
                    }
                }
            } elseif ($idVeiculoPesquisado > 0 && $novoIdVeiculo > 0) {
                $stmtUpdVP = $pdo->prepare("UPDATE cb_veiculoPesquisado SET idVeiculo = ? WHERE idVeiculoPesquisado = ?");
                $stmtUpdVP->execute([$novoIdVeiculo, $idVeiculoPesquisado]);
            }

            // 3. Atualizar totalPassageiros consolidado em cb_pesquisa
            if ($idPesquisa > 0) {
                $stmtSomaEd = $pdo->prepare("
                    SELECT COALESCE(SUM(CASE WHEN c.quantidade >= 0 THEN c.quantidade ELSE 0 END), 0)
                    FROM cb_contagem c
                    JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                    WHERE pp.idPesquisa = ?
                ");
                $stmtSomaEd->execute([$idPesquisa]);
                $totCons = (int)$stmtSomaEd->fetchColumn();
                $pdo->prepare("UPDATE cb_pesquisa SET totalPassageiros = ? WHERE idPesquisa = ?")->execute([$totCons > 0 ? $totCons : $novosPassageiros, $idPesquisa]);
            }

            echo json_encode([
                'success' => true,
                'message' => 'Registro atualizado com sucesso!',
                'idContagem' => $idContagem,
                'idPesquisa' => $idPesquisa,
                'idVeiculoPesquisado' => $idVeiculoPesquisado,
                'novaOcupacao' => $novaOcupacao,
                'novosPassageiros' => $novosPassageiros,
                'novoIdVeiculo' => $novoIdVeiculo,
                'novoPrefixo' => $novoPrefixo,
                'novaEmpresa' => $novaEmpresaNome
            ]);
            exit;
        }

        // -------------------------------------------------------------
        // 14. OBSERVAÇÃO GERAL DO PESQUISADOR (SOLICITAÇÃO DE REGISTRO PERDIDO)
        // -------------------------------------------------------------
        elseif ($action === 'criar_observacao_geral') {
            $idPesquisaOg = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : 0;
            $idPPOg       = !empty($_POST['idPesquisaPesquisador']) ? (int)$_POST['idPesquisaPesquisador'] : null;
            $idLinhaOg    = !empty($_POST['idLinha']) ? (int)$_POST['idLinha'] : null;
            $idLocalOg    = !empty($_POST['idLocal']) ? (int)$_POST['idLocal'] : null;
            $idVeiculoOg  = !empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : null;
            $horaPassOg   = trim((string)($_POST['horaPassagem'] ?? ''));
            $qtdOg        = isset($_POST['quantidade']) ? max(0, (int)$_POST['quantidade']) : 0;
            $viagemOg     = trim((string)($_POST['viagem'] ?? ''));
            $tipoOpOg     = trim((string)($_POST['tipoOperacao'] ?? 'embarque'));
            $tipoContOg   = trim((string)($_POST['tipoContagem'] ?? 'quantidade'));
            $justifOg     = trim((string)($_POST['justificativa'] ?? ''));

            if ($idPesquisaOg <= 0 || $horaPassOg === '') {
                echo json_encode(['success' => false, 'message' => 'Informe a pesquisa e o horário em que o ônibus passou.']);
                exit;
            }

            $stmtInsOg = $pdo->prepare("
                INSERT INTO cb_observacoes_gerais
                (idPesquisa, idPesquisaPesquisador, idUsuario, idLinha, idLocal, idVeiculo, horaPassagem, quantidade, viagem, tipoOperacao, tipoContagem, justificativa, status, dataCriacao)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendente', NOW())
            ");
            $stmtInsOg->execute([
                $idPesquisaOg, $idPPOg, $usuarioId, $idLinhaOg, $idLocalOg, $idVeiculoOg,
                $horaPassOg, $qtdOg, $viagemOg !== '' ? $viagemOg : null,
                $tipoOpOg !== '' ? $tipoOpOg : 'embarque',
                $tipoContOg !== '' ? $tipoContOg : 'quantidade',
                $justifOg !== '' ? $justifOg : null
            ]);

            echo json_encode(['success' => true, 'message' => 'Observação geral enviada para aprovação!']);
            exit;
        }

        // -------------------------------------------------------------
        // 15. ACEITAR OU REJEITAR OBSERVAÇÃO ESTRUTURADA EM REGISTRO EXISTENTE
        // -------------------------------------------------------------
        elseif ($action === 'decidir_observacao_registro') {
            if ($isVisualizador || (!$isAdmin && !$isSupervisor && !$isGerente)) {
                echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
                exit;
            }
            $idContagemDec = !empty($_POST['idContagem']) ? (int)$_POST['idContagem'] : 0;
            $decisao       = isset($_POST['decisao']) ? strtolower(trim((string)$_POST['decisao'])) : '';
            if ($idContagemDec <= 0 || !in_array($decisao, ['aceitar', 'rejeitar'], true)) {
                echo json_encode(['success' => false, 'message' => 'Parâmetros inválidos.']);
                exit;
            }

            $stmtInfoC = $pdo->prepare("
                SELECT c.idContagem, c.idPesquisaPesquisador, c.idVeiculoPesquisado, c.quantidade,
                       c.obs_tipo_erro, c.obs_novo_id_veiculo, c.obs_nova_quantidade, c.obs_status,
                       pp.idPesquisa, p.idGerente
                FROM cb_contagem c
                JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
                JOIN cb_pesquisa p ON pp.idPesquisa = p.idPesquisa
                WHERE c.idContagem = ? LIMIT 1
            ");
            $stmtInfoC->execute([$idContagemDec]);
            $cRow = $stmtInfoC->fetch(PDO::FETCH_ASSOC);
            if (!$cRow) {
                echo json_encode(['success' => false, 'message' => 'Registro não encontrado.']);
                exit;
            }
            $idPesqDec = (int)$cRow['idPesquisa'];
            if ($isGerente && !$isAdmin && (int)$cRow['idGerente'] !== $usuarioId) {
                echo json_encode(['success' => false, 'message' => 'Sem permissão nesta pesquisa.']);
                exit;
            }
            if ($isGerente && !$isAdmin) {
                $pesqIdCoordChk = $idPesquisa;
                if ($pesqIdCoordChk <= 0 && $idContagem > 0) {
                    $stmtGetPC = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetPC->execute([$idContagem]);
                    $pesqIdCoordChk = (int)$stmtGetPC->fetchColumn();
                }
                $stmtChkCoordEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa WHERE idPesquisa = ? AND idGerente = ? LIMIT 1");
                $stmtChkCoordEd->execute([$pesqIdCoordChk, $usuarioId]);
                if ($pesqIdCoordChk <= 0 || !$stmtChkCoordEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você só pode editar registros de suas próprias pesquisas.']);
                    exit;
                }
            }

            if ($isSupervisor && !$isAdmin && !$isGerente) {
                $stmtChkS = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                $stmtChkS->execute([$idPesqDec, $usuarioId]);
                if (!$stmtChkS->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Você não está vinculado a esta pesquisa.']);
                    exit;
                }
            }

            $novaQtdRes = (int)$cRow['quantidade'];
            $novoPrefixoRes = '';
            $novaEmpRes = '';
            if ($decisao === 'aceitar') {
                $tErr = strtolower((string)$cRow['obs_tipo_erro']);
                $idPPDec = (int)$cRow['idPesquisaPesquisador'];

                if (($tErr === 'veiculo' || $tErr === 'ambos') && !empty($cRow['obs_novo_id_veiculo'])) {
                    $novoIdV = (int)$cRow['obs_novo_id_veiculo'];
                    $stmtFindVP = $pdo->prepare("SELECT idVeiculoPesquisado FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? AND idVeiculo = ? LIMIT 1");
                    $stmtFindVP->execute([$idPPDec, $novoIdV]);
                    $novoVP = (int)$stmtFindVP->fetchColumn();
                    if ($novoVP <= 0) {
                        $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)")->execute([$idPesqDec, $idPPDec, $novoIdV]);
                        $novoVP = (int)$pdo->lastInsertId();
                    }
                    if ($novoVP > 0) {
                        $pdo->prepare("UPDATE cb_contagem SET idVeiculoPesquisado = ? WHERE idContagem = ?")->execute([$novoVP, $idContagemDec]);
                    }
                    $vTblDec = cbGetVeiculoTable($pdo);
                    $stmtVInfo = $pdo->prepare("SELECT v.prefixo, COALESCE(e.nome, e.nomeEmpresa, 'S/ Empresa') as empNome FROM `$vTblDec` v LEFT JOIN cb_empresa e ON v.idEmpresa = e.idEmpresa WHERE v.idVeiculo = ? LIMIT 1");
                    $stmtVInfo->execute([$novoIdV]);
                    if ($vi = $stmtVInfo->fetch(PDO::FETCH_ASSOC)) {
                        $novoPrefixoRes = function_exists('formatarNumeroVeiculo') ? formatarNumeroVeiculo($vi['prefixo']) : $vi['prefixo'];
                        $novaEmpRes = $vi['empNome'];
                    }
                }

                if (($tErr === 'quantidade' || $tErr === 'ambos') && $cRow['obs_nova_quantidade'] !== null) {
                    $novaQtdRes = (int)$cRow['obs_nova_quantidade'];
                    $pdo->prepare("UPDATE cb_contagem SET quantidade = ? WHERE idContagem = ?")->execute([$novaQtdRes, $idContagemDec]);
                    $stmtSum = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN c.quantidade >= 0 THEN c.quantidade ELSE 0 END), 0) FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE pp.idPesquisa = ?");
                    $stmtSum->execute([$idPesqDec]);
                    $pdo->prepare("UPDATE cb_pesquisa SET totalPassageiros = ? WHERE idPesquisa = ?")->execute([(int)$stmtSum->fetchColumn(), $idPesqDec]);
                }
            }

            $novoObsStatus = ($decisao === 'aceitar') ? 'aceita' : 'rejeitada';
            $pdo->prepare("UPDATE cb_contagem SET obs_status = ?, observacao_resolvida = 1 WHERE idContagem = ?")->execute([$novoObsStatus, $idContagemDec]);

            echo json_encode([
                'success' => true,
                'message' => ($decisao === 'aceitar') ? 'Alteração aceita e aplicada ao registro!' : 'Solicitação rejeitada.',
                'decisao' => $decisao,
                'idContagem' => $idContagemDec,
                'novaQuantidade' => $novaQtdRes,
                'novoPrefixo' => $novoPrefixoRes,
                'novaEmpresa' => $novaEmpRes
            ]);
            exit;
        }

        // -------------------------------------------------------------
        // 16. ACEITAR OU REJEITAR OBSERVAÇÃO GERAL (CRIA REGISTRO FORMATADO)
        // -------------------------------------------------------------
        elseif ($action === 'decidir_observacao_geral') {
            if ($isVisualizador || (!$isAdmin && !$isGerente && !$isSupervisor)) {
                echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
                exit;
            }
            $idOg = !empty($_POST['idObsGeral']) ? (int)$_POST['idObsGeral'] : 0;
            $decisao = isset($_POST['decisao']) ? strtolower(trim((string)$_POST['decisao'])) : '';
            if ($idOg <= 0 || !in_array($decisao, ['aceitar', 'rejeitar'], true)) {
                echo json_encode(['success' => false, 'message' => 'Parâmetros inválidos.']);
                exit;
            }

            $stmtOg = $pdo->prepare("SELECT og.*, p.idGerente FROM cb_observacoes_gerais og JOIN cb_pesquisa p ON og.idPesquisa = p.idPesquisa WHERE og.idObsGeral = ? LIMIT 1");
            $stmtOg->execute([$idOg]);
            $og = $stmtOg->fetch(PDO::FETCH_ASSOC);
            if (!$og || $og['status'] !== 'pendente') {
                echo json_encode(['success' => false, 'message' => 'Observação geral não encontrada ou já decidida.']);
                exit;
            }
            $idPesqOg = (int)$og['idPesquisa'];
            if ($isGerente && !$isAdmin && (int)$og['idGerente'] !== $usuarioId) {
                echo json_encode(['success' => false, 'message' => 'Sem permissão nesta pesquisa.']);
                exit;
            }
            if ($isGerente && !$isAdmin) {
                $pesqIdCoordChk = $idPesquisa;
                if ($pesqIdCoordChk <= 0 && $idContagem > 0) {
                    $stmtGetPC = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetPC->execute([$idContagem]);
                    $pesqIdCoordChk = (int)$stmtGetPC->fetchColumn();
                }
                $stmtChkCoordEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa WHERE idPesquisa = ? AND idGerente = ? LIMIT 1");
                $stmtChkCoordEd->execute([$pesqIdCoordChk, $usuarioId]);
                if ($pesqIdCoordChk <= 0 || !$stmtChkCoordEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você só pode editar registros de suas próprias pesquisas.']);
                    exit;
                }
            }

            if ($isSupervisor && !$isAdmin && !$isGerente) {
                $stmtChkS = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                $stmtChkS->execute([$idPesqOg, $usuarioId]);
                if (!$stmtChkS->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Você não está vinculado a esta pesquisa.']);
                    exit;
                }
            }

            if ($decisao === 'aceitar') {
                $dataBase = !empty($og['dataCriacao']) ? substr((string)$og['dataCriacao'], 0, 10) : date('Y-m-d');
                $horaStr  = preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string)$og['horaPassagem']) ? $og['horaPassagem'] : date('H:i:s');
                if (strlen($horaStr) === 5) $horaStr .= ':00';
                $dataHoraNovo = $dataBase . ' ' . $horaStr;
                $qtdNova = (int)$og['quantidade'];
                $idVeicNovo = !empty($og['idVeiculo']) ? (int)$og['idVeiculo'] : null;

                $stmtInsPP = $pdo->prepare("
                    INSERT INTO cb_pesquisa_pesquisador
                    (idPesquisa, idUsuario, idLinha, idLocal, idVeiculo, viagem, tipoOperacao, tipoContagem, condTempo, turno, totalPassageiros, status, dataInicio, dataFim)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Bom', 'Matutino', ?, 'concluida', ?, ?)
                ");
                $stmtInsPP->execute([
                    $idPesqOg, (int)$og['idUsuario'], $og['idLinha'], $og['idLocal'], $idVeicNovo,
                    $og['viagem'], $og['tipoOperacao'] ?: 'embarque', $og['tipoContagem'] ?: 'quantidade',
                    $qtdNova, $dataHoraNovo, $dataHoraNovo
                ]);
                $novoIdPP = (int)$pdo->lastInsertId();

                $novoIdVP = null;
                if ($idVeicNovo > 0) {
                    $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)")->execute([$idPesqOg, $novoIdPP, $idVeicNovo]);
                    $novoIdVP = (int)$pdo->lastInsertId();
                }

                $pdo->prepare("INSERT INTO cb_contagem (idPesquisaPesquisador, idVeiculoPesquisado, quantidade, dataHora, observacao, observacao_resolvida) VALUES (?, ?, ?, ?, ?, 1)")
                    ->execute([$novoIdPP, $novoIdVP, $qtdNova, $dataHoraNovo, $og['justificativa']]);

                $stmtSum = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN c.quantidade >= 0 THEN c.quantidade ELSE 0 END), 0) FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE pp.idPesquisa = ?");
                $stmtSum->execute([$idPesqOg]);
                $pdo->prepare("UPDATE cb_pesquisa SET totalPassageiros = ? WHERE idPesquisa = ?")->execute([(int)$stmtSum->fetchColumn(), $idPesqOg]);
            }

            $novoStatusOg = ($decisao === 'aceitar') ? 'aceita' : 'rejeitada';
            $pdo->prepare("UPDATE cb_observacoes_gerais SET status = ?, idSuperiorDecisao = ?, dataDecisao = NOW() WHERE idObsGeral = ?")->execute([$novoStatusOg, $usuarioId, $idOg]);

            echo json_encode([
                'success' => true,
                'message' => ($decisao === 'aceitar') ? 'Registro criado com sucesso a partir da observação do pesquisador!' : 'Solicitação rejeitada.'
            ]);
            exit;
        }

        // -------------------------------------------------------------
        // 17. CRIAÇÃO MANUAL DE REGISTRO POR GERENTE / SUPERVISOR / ADMIN
        // -------------------------------------------------------------
        elseif ($action === 'criar_registro_superior') {
            if ($isVisualizador || (!$isAdmin && !$isGerente && !$isSupervisor)) {
                echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
                exit;
            }
            $idPesqSup  = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : 0;
            $idUsuSup   = !empty($_POST['idUsuario']) ? (int)$_POST['idUsuario'] : 0;
            $idLinhaSup = !empty($_POST['idLinha']) ? (int)$_POST['idLinha'] : null;
            $idLocalSup = !empty($_POST['idLocal']) ? (int)$_POST['idLocal'] : null;
            $idVeicSup  = !empty($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : null;
            $dataSup    = trim((string)($_POST['data'] ?? date('Y-m-d')));
            $horaSup    = trim((string)($_POST['hora'] ?? date('H:i')));
            $viagemSup  = trim((string)($_POST['viagem'] ?? ''));
            $tipoOpSup  = trim((string)($_POST['tipoOperacao'] ?? 'embarque'));
            $tipoCtSup  = trim((string)($_POST['tipoContagem'] ?? 'quantidade'));
            $tempoSup   = trim((string)($_POST['condTempo'] ?? 'Bom'));
            $turnoSup   = trim((string)($_POST['turno'] ?? 'Matutino'));
            $qtdSup     = isset($_POST['quantidade']) ? max(0, (int)$_POST['quantidade']) : 0;
            $obsSup     = trim((string)($_POST['observacao'] ?? ''));

            if ($idPesqSup <= 0 || $idUsuSup <= 0) {
                echo json_encode(['success' => false, 'message' => 'Selecione a pesquisa e o pesquisador.']);
                exit;
            }

            $stmtPChk = $pdo->prepare("SELECT idPesquisa, idGerente FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
            $stmtPChk->execute([$idPesqSup]);
            $pRowS = $stmtPChk->fetch(PDO::FETCH_ASSOC);
            if (!$pRowS) {
                echo json_encode(['success' => false, 'message' => 'Pesquisa não encontrada.']);
                exit;
            }
            if ($isGerente && !$isAdmin && (int)$pRowS['idGerente'] !== $usuarioId) {
                echo json_encode(['success' => false, 'message' => 'Você só pode criar registros em suas próprias pesquisas.']);
                exit;
            }
            if ($isGerente && !$isAdmin) {
                $pesqIdCoordChk = $idPesquisa;
                if ($pesqIdCoordChk <= 0 && $idContagem > 0) {
                    $stmtGetPC = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetPC->execute([$idContagem]);
                    $pesqIdCoordChk = (int)$stmtGetPC->fetchColumn();
                }
                $stmtChkCoordEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa WHERE idPesquisa = ? AND idGerente = ? LIMIT 1");
                $stmtChkCoordEd->execute([$pesqIdCoordChk, $usuarioId]);
                if ($pesqIdCoordChk <= 0 || !$stmtChkCoordEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você só pode editar registros de suas próprias pesquisas.']);
                    exit;
                }
            }

            if ($isSupervisor && !$isAdmin && !$isGerente) {
                $stmtChkS = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                $stmtChkS->execute([$idPesqSup, $usuarioId]);
                if (!$stmtChkS->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Você não está vinculado a esta pesquisa.']);
                    exit;
                }
            }

            if (strlen($horaSup) === 5) $horaSup .= ':00';
            $dtFull = $dataSup . ' ' . $horaSup;

            $stmtInsPP = $pdo->prepare("
                INSERT INTO cb_pesquisa_pesquisador
                (idPesquisa, idUsuario, idLinha, idLocal, idVeiculo, viagem, tipoOperacao, tipoContagem, condTempo, turno, totalPassageiros, status, dataInicio, dataFim)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'concluida', ?, ?)
            ");
            $stmtInsPP->execute([
                $idPesqSup, $idUsuSup, $idLinhaSup, $idLocalSup, $idVeicSup,
                $viagemSup !== '' ? $viagemSup : null, $tipoOpSup, $tipoCtSup, $tempoSup, $turnoSup,
                $qtdSup, $dtFull, $dtFull
            ]);
            $novoIdPP = (int)$pdo->lastInsertId();

            $novoIdVP = null;
            if ($idVeicSup > 0) {
                $pdo->prepare("INSERT INTO cb_veiculoPesquisado (idPesquisa, idPesquisaPesquisador, idVeiculo) VALUES (?, ?, ?)")->execute([$idPesqSup, $novoIdPP, $idVeicSup]);
                $novoIdVP = (int)$pdo->lastInsertId();
            }

            $pdo->prepare("INSERT INTO cb_contagem (idPesquisaPesquisador, idVeiculoPesquisado, quantidade, dataHora, observacao, observacao_resolvida) VALUES (?, ?, ?, ?, ?, 1)")
                ->execute([$novoIdPP, $novoIdVP, $qtdSup, $dtFull, $obsSup !== '' ? $obsSup : null]);

            $stmtSum = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN c.quantidade >= 0 THEN c.quantidade ELSE 0 END), 0) FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE pp.idPesquisa = ?");
            $stmtSum->execute([$idPesqSup]);
            $pdo->prepare("UPDATE cb_pesquisa SET totalPassageiros = ? WHERE idPesquisa = ?")->execute([(int)$stmtSum->fetchColumn(), $idPesqSup]);

            echo json_encode(['success' => true, 'message' => 'Registro criado com sucesso!']);
            exit;
        }

        // -------------------------------------------------------------
        // 18. EDITAR VÍNCULOS DA PESQUISA (PESQUISADORES, SUPERVISORES, VISUALIZADORES)
        // -------------------------------------------------------------
        elseif ($action === 'editar_vinculos_pesquisa') {
            if (!$isAdmin && !$isGerente && !$isSupervisor) {
                echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
                exit;
            }
            $idPesqEdV = !empty($_POST['idPesquisa']) ? (int)$_POST['idPesquisa'] : 0;
            if ($idPesqEdV <= 0) {
                echo json_encode(['success' => false, 'message' => 'Pesquisa inválida.']);
                exit;
            }
            $stmtPChk = $pdo->prepare("SELECT idPesquisa, idGerente, status FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
            $stmtPChk->execute([$idPesqEdV]);
            $pRowV = $stmtPChk->fetch(PDO::FETCH_ASSOC);
            if (!$pRowV) {
                echo json_encode(['success' => false, 'message' => 'Pesquisa não encontrada.']);
                exit;
            }
            if ($isGerente && !$isAdmin && (int)$pRowV['idGerente'] !== (int)$usuarioId) {
                echo json_encode(['success' => false, 'message' => 'Você só pode editar suas próprias pesquisas.']);
                exit;
            }
            if ($isSupervisor && !$isAdmin && !$isGerente) {
                $stChkSupEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa_supervisores WHERE idPesquisa = ? AND idUsuario = ? LIMIT 1");
                $stChkSupEd->execute([$idPesqEdV, $usuarioId]);
                if (!$stChkSupEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Você não está vinculado como supervisor desta pesquisa.']);
                    exit;
                }
            }

            $podeEditarPesqSup = true;
            $pesqIds = isset($_POST['pesquisadores']) && is_array($_POST['pesquisadores']) ? $_POST['pesquisadores'] : [];
            $supIds  = isset($_POST['supervisores']) && is_array($_POST['supervisores']) ? $_POST['supervisores'] : [];
            $visIds  = isset($_POST['visualizadores']) && is_array($_POST['visualizadores']) ? $_POST['visualizadores'] : [];
            $linIds  = isset($_POST['linhas']) && is_array($_POST['linhas']) ? $_POST['linhas'] : null;
            $locIds  = isset($_POST['locais']) && is_array($_POST['locais']) ? $_POST['locais'] : null;

            $pdo->beginTransaction();
            try {
                if (isset($_POST['nome']) && trim((string)$_POST['nome']) !== '') {
                    $novoNomeP = trim((string)$_POST['nome']);
                    $novoTipoTransp = !empty($_POST['tipoTransporte']) ? trim((string)$_POST['tipoTransporte']) : 'stco';
                    $novoViagRaw = isset($_POST['viagem']) ? trim((string)$_POST['viagem']) : '';
                    $novoViagEnum = (strcasecmp($novoViagRaw, 'Volta') === 0) ? 'Volta' : ((strcasecmp($novoViagRaw, 'Ida') === 0) ? 'Ida' : null);
                    $novoModoC = (isset($_POST['modoContagem']) && strtolower(trim((string)$_POST['modoContagem'])) === 'percentual') ? 'percentual' : 'livre';
                    $novaObsGeralP = isset($_POST['observacaoGeral']) ? trim((string)$_POST['observacaoGeral']) : null;
                    $pdo->prepare("UPDATE cb_pesquisa SET nome = ?, tipoTransporte = ?, viagem = ?, modoContagem = ?, observacaoGeral = ? WHERE idPesquisa = ?")
                        ->execute([$novoNomeP, $novoTipoTransp, $novoViagEnum, $novoModoC, $novaObsGeralP, $idPesqEdV]);
                } elseif (isset($_POST['observacaoGeral'])) {
                    $novaObsGeralP = trim((string)$_POST['observacaoGeral']);
                    $pdo->prepare("UPDATE cb_pesquisa SET observacaoGeral = ? WHERE idPesquisa = ?")->execute([$novaObsGeralP, $idPesqEdV]);
                }

                if ($linIds !== null) {
                    $pdo->prepare("DELETE FROM cb_pesquisa_linhas WHERE idPesquisa = ?")->execute([$idPesqEdV]);
                    $stmtInsL = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_linhas (idPesquisa, idLinha) VALUES (?, ?)");
                    foreach ($linIds as $lIdV) { if ((int)$lIdV > 0) $stmtInsL->execute([$idPesqEdV, (int)$lIdV]); }
                }

                if ($locIds !== null) {
                    $pdo->prepare("DELETE FROM cb_pesquisa_locais WHERE idPesquisa = ?")->execute([$idPesqEdV]);
                    $stmtInsLoc = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_locais (idPesquisa, idLocal) VALUES (?, ?)");
                    foreach ($locIds as $locIdV) { if ((int)$locIdV > 0) $stmtInsLoc->execute([$idPesqEdV, (int)$locIdV]); }
                }

                if ($podeEditarPesqSup) {
                    $pdo->prepare("DELETE FROM cb_pesquisa_usuarios WHERE idPesquisa = ?")->execute([$idPesqEdV]);
                    $stmtInsP = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_usuarios (idPesquisa, idUsuario) SELECT ?, idusuarios FROM cb_usuarios WHERE idusuarios = ? AND ativo = 1 AND LOWER(COALESCE(cargo, '')) = 'pesquisador'");
                    foreach ($pesqIds as $uidV) { if ((int)$uidV > 0) $stmtInsP->execute([$idPesqEdV, (int)$uidV]); }

                    $pdo->prepare("DELETE FROM cb_pesquisa_supervisores WHERE idPesquisa = ?")->execute([$idPesqEdV]);
                    $stmtInsS = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_supervisores (idPesquisa, idUsuario) SELECT ?, idusuarios FROM cb_usuarios WHERE idusuarios = ? AND ativo = 1 AND (acesso = 4 OR LOWER(COALESCE(cargo, '')) = 'supervisor')");
                    foreach ($supIds as $uidV) { if ((int)$uidV > 0) $stmtInsS->execute([$idPesqEdV, (int)$uidV]); }
                }

                $pdo->prepare("DELETE FROM cb_pesquisa_visualizadores WHERE idPesquisa = ?")->execute([$idPesqEdV]);
                $stmtInsV = $pdo->prepare("INSERT IGNORE INTO cb_pesquisa_visualizadores (idPesquisa, idUsuario) SELECT ?, idusuarios FROM cb_usuarios WHERE idusuarios = ? AND ativo = 1 AND (acesso = 3 OR LOWER(COALESCE(cargo, '')) IN ('visualizador', 'observador'))");
                foreach ($visIds as $uidV) { if ((int)$uidV > 0) $stmtInsV->execute([$idPesqEdV, (int)$uidV]); }

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Pesquisa atualizada com sucesso!']);
            } catch (\Exception $exTx) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => 'Erro ao atualizar pesquisa: ' . $exTx->getMessage()]);
            }
            exit;
        }

    } catch (Exception $ex) {
        if ($isAjax) {
            echo json_encode(['success' => false, 'message' => 'Erro ao processar: ' . $ex->getMessage()]);
            exit;
        }
        $mensagemErro = "Erro ao processar ação: " . $ex->getMessage();
    }
}

// ==========================================
// CARREGAMENTO DE DADOS DA SESSÃO ATIVA E HISTÓRICO
// ==========================================

// Buscar sessão de contagem em andamento para o usuário logado
$sessaoAtiva = cbObterSessaoUsuario($pdo, $usuarioId);
if ($isGerente && !$isAdmin) {
    // Gerentes apenas criam e gerenciam pesquisas de campo
    $sessaoAtiva = null;
}
if ($sessaoAtiva) {
    if (empty($sessaoAtiva['dataInicioFormatada']) && !empty($sessaoAtiva['dataInicio'])) {
        $sessaoAtiva['dataInicioFormatada'] = date('d/m/Y H:i', strtotime($sessaoAtiva['dataInicio']));
    }
    $idsVeicsFromVP = [];
    try {
        $stmtVPs = $pdo->prepare("SELECT idVeiculo FROM cb_veiculoPesquisado WHERE idPesquisaPesquisador = ? OR (idPesquisa = ? AND idPesquisaPesquisador IS NULL)");
        $stmtVPs->execute([(int)$sessaoAtiva['idPesquisaPesquisador'], (int)$sessaoAtiva['idPesquisa']]);
        $idsVeicsFromVP = $stmtVPs->fetchAll(PDO::FETCH_COLUMN);
    } catch (\Exception $exVP) {}
    if (!empty($sessaoAtiva['idVeiculo']) && !in_array($sessaoAtiva['idVeiculo'], $idsVeicsFromVP)) {
        $idsVeicsFromVP[] = (int)$sessaoAtiva['idVeiculo'];
    }
    $sessaoAtiva['veiculosSelecionados'] = implode(',', $idsVeicsFromVP);
}

// Histórico de lançamentos da sessão ativa (salvamentos e correções)
$registrosSessao = [];
if ($sessaoAtiva) {
    try {
        $registrosSessao = cbFetchLogsSessao($pdo, (int)$sessaoAtiva['idPesquisaPesquisador'], 15);
    } catch (\PDOException $e) {}
}

// Carregar pesquisas disponíveis para o usuário iniciar contagem
$pesquisasDisponiveis = [];
try {
    if ($isAdmin) {
        $stmtP = $pdo->query("SELECT p.*, COALESCE(u.nome, u.login, 'Gerente') as gerenteNome FROM cb_pesquisa p LEFT JOIN cb_usuarios u ON p.idGerente = u.idusuarios WHERE p.status = 'em_andamento' ORDER BY p.idPesquisa DESC");
        $pesquisasDisponiveis = $stmtP->fetchAll();
    } elseif ($isGerente) {
        $stmtP = $pdo->prepare("SELECT p.*, COALESCE(u.nome, u.login, 'Gerente') as gerenteNome FROM cb_pesquisa p LEFT JOIN cb_usuarios u ON p.idGerente = u.idusuarios WHERE p.status = 'em_andamento' AND (p.idGerente = ? OR p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_usuarios WHERE idUsuario = ?)) ORDER BY p.idPesquisa DESC");
        $stmtP->execute([$usuarioId, $usuarioId]);
        $pesquisasDisponiveis = $stmtP->fetchAll();
    } else {
        $stmtP = $pdo->prepare("SELECT p.*, COALESCE(u.nome, u.login, 'Gerente') as gerenteNome FROM cb_pesquisa p LEFT JOIN cb_usuarios u ON p.idGerente = u.idusuarios WHERE p.status = 'em_andamento' AND p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_usuarios WHERE idUsuario = ?) ORDER BY p.idPesquisa DESC");
        $stmtP->execute([$usuarioId]);
        $pesquisasDisponiveis = $stmtP->fetchAll();
    }
} catch (\Exception $exP) {}

// Mapa detalhado das pesquisas para filtrar Linhas e Locais no JavaScript
$pesquisasDetalhadasMap = [];
if (!empty($pesquisasDisponiveis)) {
    foreach ($pesquisasDisponiveis as $pItem) {
        $pId = (int)$pItem['idPesquisa'];
        $linhasItem = [];
        $locaisItem = [];
        try {
            $stmtL = $pdo->prepare("SELECT l.idLinha, l.numero, l.descricao FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ? ORDER BY l.numero ASC");
            $stmtL->execute([$pId]);
            $linhasItem = $stmtL->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $exL) {}
        try {
            $stmtLoc = $pdo->prepare("SELECT loc.idLocal, loc.local, loc.regiao FROM cb_pesquisa_locais ploc JOIN cb_locais loc ON ploc.idLocal = loc.idLocal WHERE ploc.idPesquisa = ? ORDER BY loc.local ASC");
            $stmtLoc->execute([$pId]);
            $locaisItem = $stmtLoc->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $exLoc) {}
        $veiculosItem = [];
        try {
            $vTblMap = cbGetVeiculoTable($pdo);
            $stmtVeicMap = $pdo->prepare("SELECT v.idVeiculo, v.prefixo, v.placa FROM cb_pesquisa_veiculos pv JOIN `$vTblMap` v ON pv.idVeiculo = v.idVeiculo WHERE pv.idPesquisa = ? ORDER BY v.prefixo ASC");
            $stmtVeicMap->execute([$pId]);
            $veiculosItem = $stmtVeicMap->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $exVM) {}
        $pesquisasDetalhadasMap[$pId] = [
            'idPesquisa' => $pId,
            'nome' => $pItem['nome'] ?? 'Pesquisa #' . $pId,
            'gerenteNome' => $pItem['gerenteNome'] ?? 'Gerente',
            'viagem' => $pItem['viagem'] ?? '',
            'tipoTransporte' => $pItem['tipoTransporte'] ?? '',
            'tipoOperacao' => $pItem['tipoOperacao'] ?? '',
            'modoContagem' => $pItem['modoContagem'] ?? 'livre',
            'linhas' => $linhasItem,
            'locais' => $locaisItem,
            'veiculos' => $veiculosItem
        ];
    }
}

// Lista de usuários pesquisadores para vincular ao criar nova pesquisa (somente cargo Pesquisador)
$usuariosPesquisadoresCriacao = [];
$usuariosSupervisoresCriacao = [];
$usuariosVisualizadoresCriacao = [];
if ($isAdmin || $isGerente) {
    try {
        $stmtU = $pdo->query("SELECT idusuarios, nome, login, cargo, acesso FROM cb_usuarios WHERE ativo = 1 AND LOWER(COALESCE(cargo, '')) = 'pesquisador' ORDER BY nome ASC");
        $usuariosPesquisadoresCriacao = $stmtU->fetchAll(PDO::FETCH_ASSOC);
        $stmtSupList = $pdo->query("SELECT idusuarios, nome, login, cargo, acesso FROM cb_usuarios WHERE ativo = 1 AND (acesso = 4 OR LOWER(COALESCE(cargo, '')) = 'supervisor') ORDER BY nome ASC");
        $usuariosSupervisoresCriacao = $stmtSupList ? $stmtSupList->fetchAll(PDO::FETCH_ASSOC) : [];
        $stmtVisList = $pdo->query("SELECT idusuarios, nome, login, cargo, acesso FROM cb_usuarios WHERE ativo = 1 AND (acesso = 3 OR LOWER(COALESCE(cargo, '')) IN ('visualizador', 'observador')) ORDER BY nome ASC");
        $usuariosVisualizadoresCriacao = $stmtVisList ? $stmtVisList->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (\Exception $exU) {}
}

// Carregar empresas disponíveis para os filtros
$empresasDisponiveis = [];
$targetEmpTable = 'cb_empresa';
$empNomeExpr = "COALESCE(NULLIF(e.nome, ''), 'PLATAFORMA')";
try {
    $checkEmpSingular = $pdo->query("SHOW TABLES LIKE 'cb_empresa'");
    if (!$checkEmpSingular || count($checkEmpSingular->fetchAll()) === 0) {
        $targetEmpTable = 'empresa';
    }
    $checkColNomeEmp = $pdo->query("SHOW COLUMNS FROM `$targetEmpTable` LIKE 'nomeEmpresa'");
    if ($checkColNomeEmp && count($checkColNomeEmp->fetchAll()) > 0) {
        $empNomeExpr = "COALESCE(NULLIF(e.nome, ''), NULLIF(e.nomeEmpresa, ''), 'PLATAFORMA')";
    }
    $stmtEmp = $pdo->query("SELECT * FROM `$targetEmpTable` ORDER BY nome");
    if ($stmtEmp) $empresasDisponiveis = $stmtEmp->fetchAll();
} catch (\Exception $e) {}

// Carregar linhas disponíveis antecipadamente para filtros e gráficos
$linhasDisponiveis = [];
try {
    $stmtL = $pdo->query("SELECT idLinha, numero, descricao, linha FROM cb_linha WHERE ativo = 1 ORDER BY numero, descricao");
    if ($stmtL) $linhasDisponiveis = $stmtL->fetchAll();
} catch (\Exception $e) {}

// Parâmetros de Filtro GET do Histórico e Dashboard
$visaoAtiva = (($isAdmin || $isVisualizador || $isGerente) && isset($_GET['visao']) && $_GET['visao'] === 'graficos') ? 'graficos' : 'tabela';
$graficoTipoAtivo = (!empty($_GET['grafico_tipo']) && in_array(strtolower(trim($_GET['grafico_tipo'])), ['pie', 'line', 'bar'])) ? strtolower(trim($_GET['grafico_tipo'])) : 'pie';

$filtroDataInicio = !empty($_GET['data_inicio']) ? trim($_GET['data_inicio']) : '';
$filtroDataFim    = !empty($_GET['data_fim']) ? trim($_GET['data_fim']) : '';
$filtroHoraInicio = !empty($_GET['hora_inicio']) ? trim($_GET['hora_inicio']) : '';
$filtroHoraFim    = !empty($_GET['hora_fim']) ? trim($_GET['hora_fim']) : '';
$filtroPesquisa   = !empty($_GET['idPesquisa']) ? (int)$_GET['idPesquisa'] : 0;
$filtroEmpresa    = !empty($_GET['idEmpresa']) ? (int)$_GET['idEmpresa'] : 0;
$filtroLinha      = !empty($_GET['idLinha']) ? (int)$_GET['idLinha'] : 0;
$filtroVeiculo    = !empty($_GET['idVeiculo']) ? (int)$_GET['idVeiculo'] : 0;
$filtroLocal      = !empty($_GET['idLocal']) ? (int)$_GET['idLocal'] : 0;
$filtroTipoOp     = !empty($_GET['tipoOperacao']) ? trim($_GET['tipoOperacao']) : '';
$filtroUsuario    = !empty($_GET['idUsuario']) ? (int)$_GET['idUsuario'] : 0;

if ($isVisualizador && !$isAdmin) {
    $filtroUsuario = 0;
}

// Pesquisas disponíveis para filtro no Dashboard e Gráficos
$pesquisasFiltroDisponiveis = [];
try {
    if ($isAdmin) {
        $stmtPF = $pdo->query("SELECT idPesquisa, nome, status FROM cb_pesquisa WHERE LOWER(COALESCE(status, '')) != 'cancelada' ORDER BY idPesquisa DESC");
        $pesquisasFiltroDisponiveis = $stmtPF ? $stmtPF->fetchAll(PDO::FETCH_ASSOC) : [];
    } elseif ($isVisualizador) {
        $stmtPF = $pdo->prepare("SELECT idPesquisa, nome, status FROM cb_pesquisa WHERE LOWER(COALESCE(status, '')) != 'cancelada' AND idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_visualizadores WHERE idUsuario = ?) ORDER BY idPesquisa DESC");
        $stmtPF->execute([$usuarioId]);
        $pesquisasFiltroDisponiveis = $stmtPF->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($isGerente) {
        $stmtPF = $pdo->prepare("SELECT idPesquisa, nome, status FROM cb_pesquisa WHERE LOWER(COALESCE(status, '')) != 'cancelada' AND idGerente = ? ORDER BY idPesquisa DESC");
        $stmtPF->execute([$usuarioId]);
        $pesquisasFiltroDisponiveis = $stmtPF->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($isSupervisor) {
        $stmtPF = $pdo->prepare("SELECT idPesquisa, nome, status FROM cb_pesquisa WHERE LOWER(COALESCE(status, '')) != 'cancelada' AND idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_supervisores WHERE idUsuario = ?) ORDER BY idPesquisa DESC");
        $stmtPF->execute([$usuarioId]);
        $pesquisasFiltroDisponiveis = $stmtPF->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtPF = $pdo->prepare("SELECT idPesquisa, nome, status FROM cb_pesquisa WHERE LOWER(COALESCE(status, '')) != 'cancelada' AND (idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_usuarios WHERE idUsuario = ?) OR idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_pesquisador WHERE idUsuario = ?)) ORDER BY idPesquisa DESC");
        $stmtPF->execute([$usuarioId, $usuarioId]);
        $pesquisasFiltroDisponiveis = $stmtPF->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (\Exception $exPF) {}

// Metadados detalhados das pesquisas para criação manual de registros por Admin / Gerente / Supervisor
$pesquisasMetaSuperiores = [];
if ($isAdmin || $isGerente || $isSupervisor) {
    foreach ($pesquisasFiltroDisponiveis as $pfMeta) {
        $pidM = (int)$pfMeta['idPesquisa'];
        $linM = []; $locM = []; $usuM = [];
        try {
            $stLM = $pdo->prepare("SELECT l.idLinha, l.numero, l.descricao FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ? ORDER BY l.numero ASC");
            $stLM->execute([$pidM]);
            $linM = $stLM->fetchAll(PDO::FETCH_ASSOC);
            if (empty($linM)) {
                $linM = $linhasDisponiveis;
            }
            $stLocM = $pdo->prepare("SELECT loc.idLocal, loc.local FROM cb_pesquisa_locais ploc JOIN cb_locais loc ON ploc.idLocal = loc.idLocal WHERE ploc.idPesquisa = ? ORDER BY loc.local ASC");
            $stLocM->execute([$pidM]);
            $locM = $stLocM->fetchAll(PDO::FETCH_ASSOC);
            $stUM = $pdo->prepare("SELECT u.idusuarios, COALESCE(u.nome, u.login) as nome FROM cb_pesquisa_usuarios pu JOIN cb_usuarios u ON pu.idUsuario = u.idusuarios WHERE pu.idPesquisa = ? AND u.ativo = 1 AND LOWER(COALESCE(u.cargo, '')) = 'pesquisador' ORDER BY u.nome ASC");
            $stUM->execute([$pidM]);
            $usuM = $stUM->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $exM) {}
        $pesquisasMetaSuperiores[$pidM] = [
            'idPesquisa' => $pidM,
            'nome' => $pfMeta['nome'] ?? ('Pesquisa #' . $pidM),
            'linhas' => $linM,
            'locais' => $locM,
            'usuarios' => $usuM
        ];
    }
}

// Seleção de linhas para os gráficos de linhas e barras (até 10 linhas para comparação)
$filtroLinhasComparar = [];
if (!empty($_GET['linhas_comparar'])) {
    if (is_array($_GET['linhas_comparar'])) {
        $filtroLinhasComparar = array_filter(array_map('intval', $_GET['linhas_comparar']));
    } elseif (is_string($_GET['linhas_comparar'])) {
        $filtroLinhasComparar = array_filter(array_map('intval', explode(',', $_GET['linhas_comparar'])));
    }
}
if (count($filtroLinhasComparar) > 10) {
    $filtroLinhasComparar = array_slice($filtroLinhasComparar, 0, 10);
}
if ($isVisualizador && !$isAdmin) {
    $filtroLinhasComparar = [];
}

// Usuários disponíveis para filtro do Dashboard (Gerente e Administrador)
$usuariosPesquisadores = [];
if ($canViewAllContagens) {
    try {
        $stmtUsersList = $pdo->query("SELECT idusuarios, nome, login, cargo FROM cb_usuarios ORDER BY nome ASC");
        if ($stmtUsersList) {
            $usuariosPesquisadores = $stmtUsersList->fetchAll();
        }
    } catch (\Exception $e) {}
}

// =========================================================================
// INICIALIZAÇÃO DE VARIÁVEIS DO DASHBOARD FORA DO TRY BLOCK (GARANTIA DE TIPO)
// =========================================================================
$historicoUsuario = [];
$totalSessoesUsuario = 0;
$totalPassageirosUsuario = 0;
$totalCorrecoesUsuario = 0;
$totalEmbarquesPeriodo = 0;
$totalDesembarquesPeriodo = 0;
$passageirosTotaisPeriodo = 0;
$somaOcupacaoPercent = 0;
$qtdPercentContagens = 0;

$dadosTabelaLinhaVeiculoDataHora = [];
$t1TotalEmbarques = 0;
$t1TotalDesembarques = 0;
$t1TotalPassageiros = 0;
$t1SomaOcupacao = 0;
$t1TotalRegistros = 0;
$t1MediaOcupacao = 0;
$dadosTabelaPesquisas = [];

try {
    $whereClauses = [];
    $paramsHist   = [];
    $whereClausesT1 = [];
    $paramsT1       = [];

    // Desconsidera contagens canceladas do Histórico, KPIs e Dashboard
    $whereClauses[]   = "LOWER(COALESCE(p.status, '')) != 'cancelada'";
    $whereClausesT1[] = "LOWER(COALESCE(p.status, '')) != 'cancelada'";

    // Restrição de visualização no Dashboard:
    // Administrador / Observador: vê tudo (ou filtra por pesquisador se selecionado)
    // Gerente: SÓ PODE VER REGISTROS NO DASHBOARD DE SUAS PRÓPRIAS PESQUISAS!
    // Supervisor: SÓ PODE VER REGISTROS DAS PESQUISAS EM QUE ESTÁ VINCULADO!
    // Pesquisador comum: vê apenas seus próprios registros
    if ($isAdmin) {
        if ($filtroUsuario > 0) {
            $whereClauses[]   = "c.idUsuario = ?";
            $paramsHist[]     = $filtroUsuario;
            $whereClausesT1[] = "c.idUsuario = ?";
            $paramsT1[]       = $filtroUsuario;
        } else {
            $whereClauses[]   = "1=1";
            $whereClausesT1[] = "1=1";
        }
    } elseif ($isVisualizador) {
        $whereClauses[]   = "p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_visualizadores WHERE idUsuario = ?)";
        $paramsHist[]     = $usuarioId;
        $whereClausesT1[] = "p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_visualizadores WHERE idUsuario = ?)";
        $paramsT1[]       = $usuarioId;
    } elseif ($isGerente) {
        $whereClauses[]   = "p.idGerente = ?";
        $paramsHist[]     = $usuarioId;
        $whereClausesT1[] = "p.idGerente = ?";
        $paramsT1[]       = $usuarioId;
        if ($filtroUsuario > 0) {
            $whereClauses[]   = "c.idUsuario = ?";
            $paramsHist[]     = $filtroUsuario;
            $whereClausesT1[] = "c.idUsuario = ?";
            $paramsT1[]       = $filtroUsuario;
        }
    } elseif ($isSupervisor) {
        $whereClauses[]   = "p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_supervisores WHERE idUsuario = ?)";
        $paramsHist[]     = $usuarioId;
        $whereClausesT1[] = "p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_supervisores WHERE idUsuario = ?)";
        $paramsT1[]       = $usuarioId;
        if ($filtroUsuario > 0) {
            $whereClauses[]   = "c.idUsuario = ?";
            $paramsHist[]     = $filtroUsuario;
            $whereClausesT1[] = "c.idUsuario = ?";
            $paramsT1[]       = $filtroUsuario;
        }
    } else {
        $whereClauses[]   = "c.idUsuario = ?";
        $paramsHist[]     = $usuarioId;
        $whereClausesT1[] = "c.idUsuario = ?";
        $paramsT1[]       = $usuarioId;
    }

    if ($filtroDataInicio !== '') {
        $whereClauses[]   = "DATE(c.dataInicio) >= ?";
        $paramsHist[]     = $filtroDataInicio;
        $whereClausesT1[] = "DATE(COALESCE(ct.dataHora, c.dataInicio)) >= ?";
        $paramsT1[]       = $filtroDataInicio;
    }
    if ($filtroDataFim !== '') {
        $whereClauses[]   = "DATE(c.dataInicio) <= ?";
        $paramsHist[]     = $filtroDataFim;
        $whereClausesT1[] = "DATE(COALESCE(ct.dataHora, c.dataInicio)) <= ?";
        $paramsT1[]       = $filtroDataFim;
    }
    if ($filtroHoraInicio !== '') {
        $whereClauses[]   = "TIME(c.dataInicio) >= ?";
        $paramsHist[]     = $filtroHoraInicio . ':00';
        $whereClausesT1[] = "TIME(COALESCE(ct.dataHora, c.dataInicio)) >= ?";
        $paramsT1[]       = $filtroHoraInicio . ':00';
    }
    if ($filtroHoraFim !== '') {
        $whereClauses[]   = "TIME(c.dataInicio) <= ?";
        $paramsHist[]     = $filtroHoraFim . ':59';
        $whereClausesT1[] = "TIME(COALESCE(ct.dataHora, c.dataInicio)) <= ?";
        $paramsT1[]       = $filtroHoraFim . ':59';
    }
    if (($graficoTipoAtivo === 'bar' || $graficoTipoAtivo === 'line') && !empty($filtroLinhasComparar)) {
        $inPlaceholders = implode(',', array_fill(0, count($filtroLinhasComparar), '?'));
        $whereClauses[]   = "c.idLinha IN ($inPlaceholders)";
        $whereClausesT1[] = "c.idLinha IN ($inPlaceholders)";
        foreach ($filtroLinhasComparar as $idLComp) {
            $paramsHist[] = $idLComp;
            $paramsT1[]   = $idLComp;
        }
    } elseif ($filtroLinha > 0) {
        $whereClauses[]   = "c.idLinha = ?";
        $paramsHist[]     = $filtroLinha;
        $whereClausesT1[] = "c.idLinha = ?";
        $paramsT1[]       = $filtroLinha;
    }
    if ($filtroPesquisa > 0) {
        $whereClauses[]   = "c.idPesquisa = ?";
        $paramsHist[]     = $filtroPesquisa;
        $whereClausesT1[] = "c.idPesquisa = ?";
        $paramsT1[]       = $filtroPesquisa;
    }
    if ($filtroVeiculo > 0) {
        $whereClauses[]   = "(c.idVeiculo = ? OR EXISTS (SELECT 1 FROM cb_veiculoPesquisado vp_f WHERE vp_f.idPesquisaPesquisador = c.idPesquisaPesquisador AND vp_f.idVeiculo = ?))";
        $paramsHist[]     = $filtroVeiculo;
        $paramsHist[]     = $filtroVeiculo;
        $whereClausesT1[] = "(vp.idVeiculo = ? OR (vp.idVeiculo IS NULL AND c.idVeiculo = ?))";
        $paramsT1[]       = $filtroVeiculo;
        $paramsT1[]       = $filtroVeiculo;
    }
    if ($filtroLocal > 0) {
        $whereClauses[]   = "c.idLocal = ?";
        $paramsHist[]     = $filtroLocal;
        $whereClausesT1[] = "c.idLocal = ?";
        $paramsT1[]       = $filtroLocal;
    }
    if ($filtroEmpresa > 0) {
        $vTableFilter = cbGetVeiculoTable($pdo);
        $whereClauses[]   = "(v.idEmpresa = ? OR l.idEmpresa = ? OR EXISTS (SELECT 1 FROM cb_veiculoPesquisado vp_e JOIN `$vTableFilter` v_e ON vp_e.idVeiculo = v_e.idVeiculo WHERE vp_e.idPesquisaPesquisador = c.idPesquisaPesquisador AND v_e.idEmpresa = ?))";
        $paramsHist[]     = $filtroEmpresa;
        $paramsHist[]     = $filtroEmpresa;
        $paramsHist[]     = $filtroEmpresa;
        $whereClausesT1[] = "(v_vp.idEmpresa = ? OR (v_vp.idEmpresa IS NULL AND v.idEmpresa = ?) OR (v_vp.idEmpresa IS NULL AND v.idEmpresa IS NULL AND l.idEmpresa = ?))";
        $paramsT1[]       = $filtroEmpresa;
        $paramsT1[]       = $filtroEmpresa;
        $paramsT1[]       = $filtroEmpresa;
    }
    if ($filtroTipoOp !== '') {
        $opLower = strtolower($filtroTipoOp);
        if ($opLower === 'ida' || $opLower === 'volta') {
            $whereClauses[]   = "(LOWER(COALESCE(c.viagem, p.viagem, '')) = ? OR LOWER(COALESCE(c.tipoOperacao, '')) = ?)";
            $paramsHist[]     = $opLower;
            $paramsHist[]     = $opLower;
            $whereClausesT1[] = "(LOWER(COALESCE(c.viagem, p.viagem, '')) = ? OR LOWER(COALESCE(c.tipoOperacao, '')) = ?)";
            $paramsT1[]       = $opLower;
            $paramsT1[]       = $opLower;
        } else {
            $whereClauses[]   = "LOWER(COALESCE(c.tipoOperacao, '')) = ?";
            $paramsHist[]     = $opLower;
            $whereClausesT1[] = "LOWER(COALESCE(c.tipoOperacao, '')) = ?";
            $paramsT1[]       = $opLower;
        }
    }

    $whereSql   = implode(" AND ", $whereClauses);
    $whereSqlT1 = implode(" AND ", $whereClausesT1);

    // Subquery única reutilizada nas consultas consolidadas (soma individual de cada salvamento em cb_contagem)
    $vpWhereFilter = ($filtroVeiculo > 0)
        ? "WHERE ct_sub.quantidade >= 0 AND (vp.idVeiculo = " . (int)$filtroVeiculo . " OR (vp.idVeiculo IS NULL AND pp_sub.idVeiculo = " . (int)$filtroVeiculo . "))"
        : "WHERE ct_sub.quantidade >= 0";
    $subqueryCalcVp = "
        SELECT 
            ct_sub.idPesquisaPesquisador,
            COUNT(*) as qtdVeiculos,
            COALESCE(SUM(ct_sub.quantidade), 0) as qtdTotal
        FROM cb_contagem ct_sub
        JOIN cb_pesquisa_pesquisador pp_sub ON ct_sub.idPesquisaPesquisador = pp_sub.idPesquisaPesquisador
        LEFT JOIN cb_veiculoPesquisado vp ON ct_sub.idVeiculoPesquisado = vp.idVeiculoPesquisado
        $vpWhereFilter
        GROUP BY ct_sub.idPesquisaPesquisador
    ";

    $stmtHist = $pdo->prepare("
        SELECT c.*, p.nome as pesquisaNome, p.idGerente, p.tipoTransporte, c.idPesquisa as idContagem,
               COALESCE(c.viagem, p.viagem) as sentido, c.condTempo as condicaoTempo,
               COALESCE(DATE_FORMAT(c.dataInicio, '%d/%m/%Y %H:%i'), DATE_FORMAT(cnt_max.maxDataHora, '%d/%m/%Y %H:%i'), DATE_FORMAT(NOW(), '%d/%m/%Y %H:%i')) as dataInicioFormatada,
               DATE_FORMAT(c.dataFim, '%d/%m/%Y %H:%i') as dataFimFormatada,
               l.numero as linhaNumero, l.descricao as linhaDescricao,
               v.prefixo as veiculoPrefixo, v.placa as veiculoPlaca,
               loc.local as nomeLocal,
               COALESCE(u.nome, u.login, 'Não informado') as usuarioNome,
               COALESCE(NULLIF(calc_vp.qtdTotal, 0), c.totalPassageiros, 0) as totalPassageiros,
               (SELECT COUNT(*) FROM cb_contagem r WHERE r.idPesquisaPesquisador = c.idPesquisaPesquisador) as totalLancamentos
        FROM cb_pesquisa_pesquisador c
        JOIN cb_pesquisa p ON c.idPesquisa = p.idPesquisa
        LEFT JOIN cb_usuarios u ON c.idUsuario = u.idusuarios
        LEFT JOIN cb_linha l ON c.idLinha = l.idLinha
        LEFT JOIN cb_veiculo v ON c.idVeiculo = v.idVeiculo
        LEFT JOIN cb_locais loc ON c.idLocal = loc.idLocal
        LEFT JOIN ($subqueryCalcVp) calc_vp ON c.idPesquisaPesquisador = calc_vp.idPesquisaPesquisador
        LEFT JOIN (
            SELECT idPesquisaPesquisador, MAX(dataHora) as maxDataHora FROM cb_contagem GROUP BY idPesquisaPesquisador
        ) cnt_max ON c.idPesquisaPesquisador = cnt_max.idPesquisaPesquisador
        WHERE $whereSql
        ORDER BY c.idPesquisaPesquisador DESC
    ");
    $stmtHist->execute($paramsHist);
    $historicoUsuario = $stmtHist->fetchAll();

    foreach ($historicoUsuario as $h) {
        $totalSessoesUsuario++;
        $tot = (int)$h['totalPassageiros'];
        $totalPassageirosUsuario += $tot;
        $passageirosTotaisPeriodo += $tot;

        $op = isset($h['tipoOperacao']) ? strtolower($h['tipoOperacao']) : 'embarque';
        if (in_array($op, ['desembarque', 'volta'])) {
            $totalDesembarquesPeriodo += $tot;
        } elseif (in_array($op, ['embarque', 'ida'])) {
            $totalEmbarquesPeriodo += $tot;
        }

        // Cálculo de Ocupação %
        if ($tot >= 100) $somaOcupacaoPercent += 120;
        elseif ($tot >= 82) $somaOcupacaoPercent += 100;
        elseif ($tot >= 54) $somaOcupacaoPercent += 65;
        elseif ($tot >= 42) $somaOcupacaoPercent += 50;
        elseif ($tot >= 30) $somaOcupacaoPercent += 35;
        elseif ($tot >= 13) $somaOcupacaoPercent += 15;
        else $somaOcupacaoPercent += 0;

        $qtdPercentContagens++;
    }

    if ($canViewAllContagens && $filtroUsuario <= 0) {
        $stmtStatsCorr = $pdo->query("SELECT COUNT(*) FROM cb_contagem WHERE quantidade < 0");
        $totalCorrecoesUsuario = (int)$stmtStatsCorr->fetchColumn();
    } else {
        $targetUserCorr = ($filtroUsuario > 0) ? $filtroUsuario : $usuarioId;
        $stmtStatsCorr = $pdo->prepare("
            SELECT COUNT(*)
            FROM cb_contagem c
            JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador
            WHERE pp.idUsuario = ? AND c.quantidade < 0
        ");
        $stmtStatsCorr->execute([$targetUserCorr]);
        $totalCorrecoesUsuario = (int)$stmtStatsCorr->fetchColumn();
    }

    // Helpers de Ocupação
    if (!function_exists('cbCalcularOcupacao')) {
        function cbCalcularOcupacao($row) {
            $emb = isset($row['embarques']) ? (int)$row['embarques'] : 0;
            $des = isset($row['desembarques']) ? (int)$row['desembarques'] : 0;
            $ocupInf = isset($row['ocupacaoInformada']) ? (int)$row['ocupacaoInformada'] : 0;
            $totPax = isset($row['totalPassageiros']) ? (int)$row['totalPassageiros'] : 0;

            $total = max($emb, $des, $ocupInf, $totPax);
            $qtdOnibus = isset($row['totalOnibus']) ? max(1, (int)$row['totalOnibus']) : 1;
            if ($qtdOnibus > 1) {
                $total = (int)round($total / $qtdOnibus);
            }

            $cap = isset($row['veiculoCapacidade']) ? (int)$row['veiculoCapacidade'] : 0;
            if ($cap > 0) {
                return (int)round(($total / $cap) * 100);
            }

            if ($total >= 100) return 120;
            if ($total >= 82) return 100;
            if ($total >= 54) return 65;
            if ($total >= 42) return 50;
            if ($total >= 30) return 35;
            if ($total >= 13) return 15;
            return 0;
        }
    }

    if (!function_exists('cbFormatarMediaPct')) {
        function cbFormatarMediaPct($pct) {
            return number_format((float)$pct, 1, ',', '.') . '%';
        }
    }

    if (!function_exists('cbResumoTabelaConsolidada')) {
        function cbResumoTabelaConsolidada($rows) {
            $viag = 0; $emb = 0; $des = 0; $pax = 0; $onibus = 0; $somaOcupBus = 0;
            foreach ($rows as $r) {
                $e = (int)$r['embarques'];
                $d = (int)$r['desembarques'];
                $oInf = isset($r['ocupacaoInformada']) ? (int)$r['ocupacaoInformada'] : 0;
                $rowPax = ($e + $d > 0) ? ($e + $d) : $oInf;
                $rowBus = isset($r['totalOnibus']) ? max(1, (int)$r['totalOnibus']) : (isset($r['totalSessoes']) ? max(1, (int)$r['totalSessoes']) : 1);
                $emb += $e;
                $des += $d;
                $pax += $rowPax;
                $onibus += $rowBus;
                $viag += isset($r['totalSessoes']) ? (int)$r['totalSessoes'] : (isset($r['totalViagens']) ? (int)$r['totalViagens'] : 1);
                $somaOcupBus += cbCalcularOcupacao($r) * $rowBus;
            }
            $medOcup = ($onibus > 0) ? round($somaOcupBus / $onibus, 1) : 0;
            return [
                'viag' => $viag,
                'emb' => $emb,
                'des' => $des,
                'pax' => $pax,
                'onibus' => $onibus,
                'medOcup' => $medOcup,
                'mediaPaxFmt' => cbFormatarMediaPct($medOcup)
            ];
        }
    }

    // 1. Contagens salvas individualmente por data / hora / linha / veículo (sem agrupar veículos repetidos)
    $stmtT1 = $pdo->prepare("
        SELECT 
            c.idPesquisa,
            p.nome as pesquisaNome,
            c.idPesquisaPesquisador,
            c.idLinha,
            ct.idVeiculoPesquisado,
            ct.idContagem as idContagemExibir,
            ct.idContagem as idContagemReal,
            COALESCE(vp.idVeiculo, c.idVeiculo) as idVeiculoAtual,
            COALESCE(
                DATE_FORMAT(ct.dataHora, '%d/%m/%Y'),
                DATE_FORMAT(c.dataInicio, '%d/%m/%Y'),
                DATE_FORMAT(NOW(), '%d/%m/%Y')
            ) as dataFormatada,
            COALESCE(
                DATE_FORMAT(ct.dataHora, '%H:%i:%s'),
                DATE_FORMAT(c.dataInicio, '%H:%i:%s'),
                '00:00:00'
            ) as horaFormatada,
            $empNomeExpr as empresaNome,
            e.idEmpresa as empresaId,
            COALESCE(loc.local, 'Estação Lapa') as localNome,
            COALESCE(NULLIF(l.numero, ''), CONCAT('Linha #', c.idLinha)) as linhaNumero,
            COALESCE(l.descricao, l.linha, '') as linhaDescricao,
            COALESCE(NULLIF(v_vp.prefixo, 0), v_vp.placa, NULLIF(v.prefixo, 0), v.placa, 'S/ Veículo') as veiculoPrefixo,
            COALESCE(v_vp.capacidade, v.capacidade) as veiculoCapacidade,
            NULLIF(COALESCE(c.viagem, p.viagem), '') as sentido,
            COALESCE(NULLIF(c.tipoOperacao, ''), 'Embarque') as tipoOperacao,
            COALESCE(u.nome, u.login, CONCAT('Pesquisador #', c.idUsuario)) as pesquisadorNome,
            COALESCE(u.cargo, 'Pesquisador') as pesquisadorCargo,
            CASE WHEN LOWER(c.tipoOperacao) IN ('embarque', 'ida') THEN ct.quantidade ELSE 0 END as embarques,
            CASE WHEN LOWER(c.tipoOperacao) IN ('desembarque', 'volta') THEN ct.quantidade ELSE 0 END as desembarques,
            CASE WHEN LOWER(c.tipoOperacao) = 'ocupação' OR LOWER(c.tipoOperacao) = 'ocupacao' THEN ct.quantidade ELSE 0 END as ocupacaoInformada,
            CASE WHEN LOWER(c.tipoContagem) LIKE '%perc%' THEN ct.quantidade ELSE NULL END as mediaPercentual,
            ct.observacao as observacaoContagem,
            ct.observacao_resolvida as observacaoResolvida,
            ct.obs_tipo_erro,
            ct.obs_novo_id_veiculo,
            ct.obs_nova_quantidade,
            ct.obs_status,
            COALESCE(NULLIF(v_obs.prefixo, 0), v_obs.placa, '') as obsNovoVeiculoPrefixo,
            1 as totalRegistros
        FROM cb_contagem ct
        JOIN cb_pesquisa_pesquisador c ON ct.idPesquisaPesquisador = c.idPesquisaPesquisador
        JOIN cb_pesquisa p ON c.idPesquisa = p.idPesquisa
        LEFT JOIN cb_usuarios u ON c.idUsuario = u.idusuarios
        LEFT JOIN cb_linha l ON c.idLinha = l.idLinha
        LEFT JOIN cb_veiculo v ON c.idVeiculo = v.idVeiculo
        LEFT JOIN cb_locais loc ON c.idLocal = loc.idLocal
        LEFT JOIN cb_veiculoPesquisado vp ON ct.idVeiculoPesquisado = vp.idVeiculoPesquisado
        LEFT JOIN cb_veiculo v_vp ON vp.idVeiculo = v_vp.idVeiculo
        LEFT JOIN cb_veiculo v_obs ON ct.obs_novo_id_veiculo = v_obs.idVeiculo
        LEFT JOIN `$targetEmpTable` e ON COALESCE(v_vp.idEmpresa, v.idEmpresa, l.idEmpresa) = e.idEmpresa
        WHERE ct.quantidade >= 0 AND $whereSqlT1
        ORDER BY COALESCE(ct.dataHora, c.dataInicio) DESC, ct.idContagem DESC
    ");
    $stmtT1->execute($paramsT1);
    $dadosTabelaLinhaVeiculoDataHora = $stmtT1->fetchAll();

    $t1TotalRegistros = count($dadosTabelaLinhaVeiculoDataHora);
    foreach ($dadosTabelaLinhaVeiculoDataHora as $rowT1) {
        $e = (int)$rowT1['embarques'];
        $d = (int)$rowT1['desembarques'];
        $p = max($e, $d);
        if ($p == 0 && !empty($rowT1['ocupacaoInformada'])) $p = (int)$rowT1['ocupacaoInformada'];
        $t1TotalEmbarques += $e;
        $t1TotalDesembarques += $d;
        $t1TotalPassageiros += $p;
        $t1SomaOcupacao += cbCalcularOcupacao($rowT1);
    }
    $t1MediaOcupacao = ($t1TotalRegistros > 0) ? round($t1SomaOcupacao / $t1TotalRegistros, 1) : 0;

    // --- DADOS DA TABELA "VISÃO POR PESQUISA" NO DASHBOARD ---
    // Na Visão por Pesquisa, NÃO APARECE O PESQUISADOR, APENAS O GERENTE!
    // Usuário comum (Pesquisador) não tem acesso à Visão por Pesquisa.
    // Gerente só vê suas próprias pesquisas, Admin vê todas.
    if ($isAdmin || $isGerente || $isVisualizador || $isSupervisor) {
    try {
        $wherePesqDash = [];
        $paramsPesqDash = [];

        $wherePesqDash[] = "LOWER(COALESCE(p.status, '')) != 'cancelada'";

        if ($isGerente && !$isAdmin) {
            $wherePesqDash[] = "p.idGerente = ?";
            $paramsPesqDash[] = $usuarioId;
        } elseif ($isVisualizador && !$isAdmin) {
            $wherePesqDash[] = "p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_visualizadores WHERE idUsuario = ?)";
            $paramsPesqDash[] = $usuarioId;
        } elseif ($isGerente && !$isAdmin) {
                $pesqIdCoordChk = $idPesquisa;
                if ($pesqIdCoordChk <= 0 && $idContagem > 0) {
                    $stmtGetPC = $pdo->prepare("SELECT pp.idPesquisa FROM cb_contagem c JOIN cb_pesquisa_pesquisador pp ON c.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE c.idContagem = ? LIMIT 1");
                    $stmtGetPC->execute([$idContagem]);
                    $pesqIdCoordChk = (int)$stmtGetPC->fetchColumn();
                }
                $stmtChkCoordEd = $pdo->prepare("SELECT 1 FROM cb_pesquisa WHERE idPesquisa = ? AND idGerente = ? LIMIT 1");
                $stmtChkCoordEd->execute([$pesqIdCoordChk, $usuarioId]);
                if ($pesqIdCoordChk <= 0 || !$stmtChkCoordEd->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'Acesso negado: você só pode editar registros de suas próprias pesquisas.']);
                    exit;
                }
            }

            if ($isSupervisor && !$isAdmin && !$isGerente) {
            $wherePesqDash[] = "p.idPesquisa IN (SELECT idPesquisa FROM cb_pesquisa_supervisores WHERE idUsuario = ?)";
            $paramsPesqDash[] = $usuarioId;
        }

        if ($filtroDataInicio !== '') {
            $wherePesqDash[] = "DATE(p.dataInicio) >= ?";
            $paramsPesqDash[] = $filtroDataInicio;
        }
        if ($filtroDataFim !== '') {
            $wherePesqDash[] = "DATE(p.dataInicio) <= ?";
            $paramsPesqDash[] = $filtroDataFim;
        }

        $wherePesqSql = implode(" AND ", $wherePesqDash);

        $sqlPesqDash = "
            SELECT 
                p.idPesquisa,
                p.nome as pesquisaNome,
                p.status as pesquisaStatus,
                p.tipoTransporte,
                p.viagem,
                p.dataInicio,
                p.dataFim,
                p.idGerente,
                COALESCE(uGer.nome, uGer.login, 'Gerente') as gerenteNome,
                COALESCE(SUM(CASE WHEN LOWER(pp.tipoOperacao) = 'embarque' THEN ct.quantidade ELSE 0 END), 0) as totalEmbarques,
                COALESCE(SUM(CASE WHEN LOWER(pp.tipoOperacao) = 'desembarque' THEN ct.quantidade ELSE 0 END), 0) as totalDesembarques,
                COALESCE(SUM(CASE WHEN ct.quantidade >= 0 THEN ct.quantidade ELSE 0 END), p.totalPassageiros, 0) as totalPassageiros,
                COUNT(DISTINCT ct.idContagem) as totalLancamentos
            FROM cb_pesquisa p
            LEFT JOIN cb_usuarios uGer ON p.idGerente = uGer.idusuarios
            LEFT JOIN cb_pesquisa_pesquisador pp ON p.idPesquisa = pp.idPesquisa
            LEFT JOIN cb_contagem ct ON pp.idPesquisaPesquisador = ct.idPesquisaPesquisador
            WHERE $wherePesqSql
            GROUP BY p.idPesquisa
            ORDER BY p.idPesquisa DESC
        ";
        $stmtPesqDash = $pdo->prepare($sqlPesqDash);
        $stmtPesqDash->execute($paramsPesqDash);
        $rowsPesqDash = $stmtPesqDash->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rowsPesqDash as &$rP) {
            $pId = (int)$rP['idPesquisa'];
            $stmtL = $pdo->prepare("SELECT l.numero FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ?");
            $stmtL->execute([$pId]);
            $rP['linhasStr'] = implode(', ', $stmtL->fetchAll(PDO::FETCH_COLUMN));

            $stmtLoc = $pdo->prepare("SELECT loc.local FROM cb_pesquisa_locais ploc JOIN cb_locais loc ON ploc.idLocal = loc.idLocal WHERE ploc.idPesquisa = ?");
            $stmtLoc->execute([$pId]);
            $rP['locaisStr'] = implode(', ', $stmtLoc->fetchAll(PDO::FETCH_COLUMN));

            $stmtOgCnt = $pdo->prepare("SELECT COUNT(*) FROM cb_observacoes_gerais WHERE idPesquisa = ? AND status = 'pendente'");
            $stmtOgCnt->execute([$pId]);
            $rP['obsGeraisPendentes'] = (int)$stmtOgCnt->fetchColumn();
        }
        unset($rP);
        $dadosTabelaPesquisas = $rowsPesqDash;
    } catch (\Exception $exPDash) {
        $dadosTabelaPesquisas = [];
    }
    } else {
        $dadosTabelaPesquisas = [];
    }

} catch (PDOException $e) {
    error_log("Erro no carregamento do dashboard: " . $e->getMessage());
}

$mediaOcupacaoVal = ($qtdPercentContagens > 0) ? round($somaOcupacaoPercent / $qtdPercentContagens, 1) : 0;
$mediaOcupacaoFmt = number_format($mediaOcupacaoVal, 1, ',', '.') . '%';

// --- RESUMO CONSOLIDADO DE MÉTRICAS DA TABELA GERAL DO DASHBOARD PARA OS CARDS DE KPI E RODAPÉ ---
$t1_viag = count($dadosTabelaLinhaVeiculoDataHora);
$t1_emb = $t1TotalEmbarques;
$t1_des = $t1TotalDesembarques;
$t1_pax = $t1TotalPassageiros;
$t1_onibus = $t1TotalRegistros;
$t1_medOcup = $t1MediaOcupacao;
$t1_mediaPaxFmt = function_exists('cbFormatarMediaPct') ? cbFormatarMediaPct($t1_medOcup) : ($t1_medOcup . '%');

$dashKpisMap = [
    'dash-all' => [
        'viagens' => number_format($totalSessoesUsuario, 0, ',', '.'),
        'embarques' => number_format($totalEmbarquesPeriodo, 0, ',', '.'),
        'desembarques' => number_format($totalDesembarquesPeriodo, 0, ',', '.'),
        'ocupacao' => $mediaOcupacaoFmt,
        'passageiros' => number_format($passageirosTotaisPeriodo, 0, ',', '.'),
        'mediaPax' => $mediaOcupacaoFmt,
        'qtdOnibus' => $totalSessoesUsuario,
        'contextLabel' => 'Geral'
    ],
    'dash-t1' => [
        'viagens' => number_format($t1_viag, 0, ',', '.'),
        'embarques' => number_format($t1_emb, 0, ',', '.'),
        'desembarques' => number_format($t1_des, 0, ',', '.'),
        'ocupacao' => number_format($t1_medOcup, 1, ',', '.') . '%',
        'passageiros' => number_format($t1_pax, 0, ',', '.'),
        'mediaPax' => $t1_mediaPaxFmt,
        'qtdOnibus' => $t1_onibus,
        'contextLabel' => 'Geral'
    ]
];

if (!isset($visaoAtiva) || (!$isAdmin && !$isVisualizador && !$isGerente)) {
    $visaoAtiva = (($isAdmin || $isVisualizador || $isGerente) && isset($_GET['visao']) && $_GET['visao'] === 'graficos') ? 'graficos' : 'tabela';
}
if (!isset($graficoTipoAtivo)) {
    $graficoTipoAtivo = (!empty($_GET['grafico_tipo']) && in_array(strtolower(trim($_GET['grafico_tipo'])), ['pie', 'line', 'bar'])) ? strtolower(trim($_GET['grafico_tipo'])) : 'pie';
}
if (!isset($filtroLinhasComparar)) {
    $filtroLinhasComparar = [];
}

// Intervalo de contagem para exibição informativa ("de que dia/hora até que dia/hora está contando")
$periodoContagemDe = '';
$periodoContagemAte = '';

if (!empty($filtroDataInicio)) {
    $periodoContagemDe .= date('d/m/Y', strtotime($filtroDataInicio));
}
if (!empty($filtroHoraInicio)) {
    $periodoContagemDe .= ($periodoContagemDe !== '' ? ' às ' : '') . $filtroHoraInicio;
}

if (!empty($filtroDataFim)) {
    $periodoContagemAte .= date('d/m/Y', strtotime($filtroDataFim));
}
if (!empty($filtroHoraFim)) {
    $periodoContagemAte .= ($periodoContagemAte !== '' ? ' às ' : '') . $filtroHoraFim;
}

if ($periodoContagemDe === '' || $periodoContagemAte === '') {
    $minDt = null;
    $maxDt = null;
    if (!empty($dadosTabelaLinhaVeiculoDataHora)) {
        foreach ($dadosTabelaLinhaVeiculoDataHora as $rDt) {
            $dPart = !empty($rDt['dataFormatada']) ? trim((string)$rDt['dataFormatada']) : '';
            $hPart = !empty($rDt['horaFormatada']) ? trim((string)$rDt['horaFormatada']) : '00:00';
            if ($dPart !== '') {
                $dp = explode('/', $dPart);
                if (count($dp) === 3) {
                    $hNorm = (strlen($hPart) === 5) ? ($hPart . ':00') : $hPart;
                    $ts = strtotime("{$dp[2]}-{$dp[1]}-{$dp[0]} {$hNorm}");
                    if ($ts) {
                        if ($minDt === null || $ts < $minDt) $minDt = $ts;
                        if ($maxDt === null || $ts > $maxDt) $maxDt = $ts;
                    }
                }
            }
        }
    }
    if ($periodoContagemDe === '') {
        $periodoContagemDe = $minDt ? date('d/m/Y \à\s H:i', $minDt) : date('d/m/Y') . ' às 00:00';
    }
    if ($periodoContagemAte === '') {
        $periodoContagemAte = $maxDt ? date('d/m/Y \à\s H:i', $maxDt) : date('d/m/Y') . ' às 23:59';
    }
}
$textoPeriodoContando = "Contando de <strong>" . htmlspecialchars($periodoContagemDe) . "</strong> até <strong>" . htmlspecialchars($periodoContagemAte) . "</strong>";

// Nome da linha filtrada para exibição detalhada no gráfico
$filtroLinhaNomeExibicao = 'Todas as Linhas';
if ($filtroLinha > 0 && !empty($linhasDisponiveis)) {
    foreach ($linhasDisponiveis as $ld) {
        if ((int)$ld['idLinha'] === (int)$filtroLinha) {
            $cod = !empty($ld['numero']) ? trim($ld['numero']) : ('Linha #' . $ld['idLinha']);
            $desc = trim(!empty($ld['descricao']) ? $ld['descricao'] : (!empty($ld['linha']) ? $ld['linha'] : ''));
            $filtroLinhaNomeExibicao = $cod . ($desc !== '' ? ' - ' . $desc : '');
            break;
        }
    }
}

// Prepara dados dos gráficos para a visão gráfica do Dashboard
$chartDataPayload = [
    'embarques' => (int)$t1TotalEmbarques,
    'desembarques' => (int)$t1TotalDesembarques,
    'totalPassageiros' => (int)$t1TotalPassageiros,
    'totalRegistros' => (int)$t1TotalRegistros,
    'periodoTexto' => strip_tags($textoPeriodoContando),
    'linhaFiltroNome' => $filtroLinhaNomeExibicao,
    'linhas' => [
        'labels' => [],
        'fullLabels' => [],
        'passageiros' => [],
        'ocupacao' => [],
        'embarques' => [],
        'desembarques' => []
    ],
    'horas' => [
        'labels' => [],
        'passageiros' => [],
        'embarques' => [],
        'desembarques' => [],
        'linhasDatasets' => []
    ]
];

if (!empty($dadosTabelaLinhaVeiculoDataHora)) {
    // Gráficos de Barras e Linhas: cada barra/linha é uma linha de ônibus, comparando até 10 linhas
    $barLinesSelected = [];
    if (!empty($filtroLinhasComparar)) {
        foreach ($filtroLinhasComparar as $idLC) {
            $foundL = null;
            foreach ($linhasDisponiveis as $ld) {
                if ((int)$ld['idLinha'] === (int)$idLC) {
                    $foundL = $ld;
                    break;
                }
            }
            $cod = $foundL && !empty($foundL['numero']) ? trim($foundL['numero']) : ('Linha #' . $idLC);
            $desc = $foundL ? trim(!empty($foundL['descricao']) ? $foundL['descricao'] : (!empty($foundL['linha']) ? $foundL['linha'] : '')) : '';
            $full = $cod . ($desc !== '' ? ' - ' . $desc : '');
            $barLinesSelected[$idLC] = [
                'idLinha'      => $idLC,
                'numero'       => $cod,
                'descricao'    => $desc,
                'fullLabel'    => $full,
                'passageiros'  => 0,
                'embarques'    => 0,
                'desembarques' => 0,
                'somaOcupacao' => 0,
                'totalViagens' => 0,
                'ocupacaoMedia' => 0
            ];
        }
    }

    $allLinesAgg = [];
    $horasAgg = [];
    $lineHourAgg = [];

    foreach ($dadosTabelaLinhaVeiculoDataHora as $rowG) {
        $rIdLinha = isset($rowG['idLinha']) ? (int)$rowG['idLinha'] : 0;
        $lNum = !empty($rowG['linhaNumero']) ? trim((string)$rowG['linhaNumero']) : 'S/ Linha';
        $lDesc = !empty($rowG['linhaDescricao']) ? trim((string)$rowG['linhaDescricao']) : '';
        $lFull = $lNum . ($lDesc !== '' ? ' - ' . $lDesc : '');

        $eRow = (int)$rowG['embarques'];
        $dRow = (int)$rowG['desembarques'];
        $pRow = max($eRow, $dRow);
        if ($pRow == 0 && !empty($rowG['ocupacaoInformada'])) $pRow = (int)$rowG['ocupacaoInformada'];
        if ($pRow == 0 && ($eRow > 0 || $dRow > 0)) $pRow = $eRow + $dRow;

        $ocupRow = cbCalcularOcupacao($rowG);

        if (!empty($barLinesSelected)) {
            if (isset($barLinesSelected[$rIdLinha])) {
                $barLinesSelected[$rIdLinha]['passageiros'] += $pRow;
                $barLinesSelected[$rIdLinha]['embarques'] += $eRow;
                $barLinesSelected[$rIdLinha]['desembarques'] += $dRow;
                $barLinesSelected[$rIdLinha]['somaOcupacao'] += $ocupRow;
                $barLinesSelected[$rIdLinha]['totalViagens'] += 1;
            }
        } else {
            $aggKey = ($rIdLinha > 0) ? (string)$rIdLinha : $lNum;
            if (!isset($allLinesAgg[$aggKey])) {
                $allLinesAgg[$aggKey] = [
                    'idLinha'      => $rIdLinha,
                    'numero'       => $lNum,
                    'descricao'    => $lDesc,
                    'fullLabel'    => $lFull,
                    'passageiros'  => 0,
                    'embarques'    => 0,
                    'desembarques' => 0,
                    'somaOcupacao' => 0,
                    'totalViagens' => 0,
                    'ocupacaoMedia' => 0
                ];
            }
            $allLinesAgg[$aggKey]['passageiros'] += $pRow;
            $allLinesAgg[$aggKey]['embarques'] += $eRow;
            $allLinesAgg[$aggKey]['desembarques'] += $dRow;
            $allLinesAgg[$aggKey]['somaOcupacao'] += $ocupRow;
            $allLinesAgg[$aggKey]['totalViagens'] += 1;
        }

        $hKey = !empty($rowG['horaFormatada']) ? substr($rowG['horaFormatada'], 0, 2) . ':00' : '00:00';
        if (!isset($horasAgg[$hKey])) {
            $horasAgg[$hKey] = ['passageiros' => 0, 'embarques' => 0, 'desembarques' => 0];
        }
        $horasAgg[$hKey]['passageiros'] += $pRow;
        $horasAgg[$hKey]['embarques'] += $eRow;
        $horasAgg[$hKey]['desembarques'] += $dRow;

        $lineKey = ($rIdLinha > 0) ? (string)$rIdLinha : $lNum;
        if (!isset($lineHourAgg[$lineKey][$hKey])) {
            $lineHourAgg[$lineKey][$hKey] = ['passageiros' => 0, 'embarques' => 0, 'desembarques' => 0, 'somaOcupacao' => 0, 'totalViagens' => 0];
        }
        $lineHourAgg[$lineKey][$hKey]['passageiros'] += $pRow;
        $lineHourAgg[$lineKey][$hKey]['embarques'] += $eRow;
        $lineHourAgg[$lineKey][$hKey]['desembarques'] += $dRow;
        $lineHourAgg[$lineKey][$hKey]['somaOcupacao'] += $ocupRow;
        $lineHourAgg[$lineKey][$hKey]['totalViagens'] += 1;
    }

    if (!empty($barLinesSelected)) {
        foreach ($barLinesSelected as &$bls) {
            $bls['ocupacaoMedia'] = $bls['totalViagens'] > 0 ? round($bls['somaOcupacao'] / $bls['totalViagens'], 1) : 0;
        }
        unset($bls);
        $finalBarLines = array_values($barLinesSelected);
    } else {
        foreach ($allLinesAgg as &$ala) {
            $ala['ocupacaoMedia'] = $ala['totalViagens'] > 0 ? round($ala['somaOcupacao'] / $ala['totalViagens'], 1) : 0;
        }
        unset($ala);
        uasort($allLinesAgg, function($a, $b) {
            if ($b['ocupacaoMedia'] != $a['ocupacaoMedia']) {
                return ($b['ocupacaoMedia'] > $a['ocupacaoMedia']) ? 1 : -1;
            }
            return ($b['passageiros'] - $a['passageiros']);
        });
        $finalBarLines = array_values(array_slice($allLinesAgg, 0, 10));
    }

    $chartDataPayload['linhas']['labels'] = array_values(array_column($finalBarLines, 'numero'));
    $chartDataPayload['linhas']['fullLabels'] = array_values(array_column($finalBarLines, 'fullLabel'));
    $chartDataPayload['linhas']['passageiros'] = array_values(array_column($finalBarLines, 'passageiros'));
    $chartDataPayload['linhas']['ocupacao'] = array_values(array_column($finalBarLines, 'ocupacaoMedia'));
    $chartDataPayload['linhas']['embarques'] = array_values(array_column($finalBarLines, 'embarques'));
    $chartDataPayload['linhas']['desembarques'] = array_values(array_column($finalBarLines, 'desembarques'));

    $minH = 6;
    $maxH = 22;

    if (!empty($filtroHoraInicio)) {
        $minH = (int)substr($filtroHoraInicio, 0, 2);
    } elseif (!empty($horasAgg)) {
        $chavesHoras = array_keys($horasAgg);
        $primeiraHora = (int)substr($chavesHoras[0], 0, 2);
        if ($primeiraHora < $minH) {
            $minH = $primeiraHora;
        }
    }

    if (!empty($filtroHoraFim)) {
        $maxH = (int)substr($filtroHoraFim, 0, 2);
    } elseif (!empty($horasAgg)) {
        $chavesHoras = array_keys($horasAgg);
        $ultimaHora = (int)substr(end($chavesHoras), 0, 2);
        if ($ultimaHora > $maxH) {
            $maxH = $ultimaHora;
        }
    }

    if ($minH > $maxH) {
        $tmpH = $minH;
        $minH = $maxH;
        $maxH = $tmpH;
    }

    if (($maxH - $minH) < 3) {
        $minH = max(0, $minH - 1);
        $maxH = min(23, $maxH + 2);
    }

    $horasLabelsList = [];
    $horasCompletas = [];
    for ($h = $minH; $h <= $maxH; $h++) {
        $hKeyFmt = sprintf('%02d:00', $h);
        $horasLabelsList[] = $hKeyFmt;
        $horasCompletas[$hKeyFmt] = [
            'passageiros'  => isset($horasAgg[$hKeyFmt]) ? (int)$horasAgg[$hKeyFmt]['passageiros'] : 0,
            'embarques'    => isset($horasAgg[$hKeyFmt]) ? (int)$horasAgg[$hKeyFmt]['embarques'] : 0,
            'desembarques' => isset($horasAgg[$hKeyFmt]) ? (int)$horasAgg[$hKeyFmt]['desembarques'] : 0,
        ];
    }

    $linhasDatasets = [];
    foreach ($finalBarLines as $fLine) {
        $lKey = ($fLine['idLinha'] > 0) ? (string)$fLine['idLinha'] : $fLine['numero'];
        $paxHora = [];
        $embHora = [];
        $desHora = [];
        $ocupHora = [];
        foreach ($horasLabelsList as $hLbl) {
            $paxHora[] = isset($lineHourAgg[$lKey][$hLbl]) ? (int)$lineHourAgg[$lKey][$hLbl]['passageiros'] : 0;
            $embHora[] = isset($lineHourAgg[$lKey][$hLbl]) ? (int)$lineHourAgg[$lKey][$hLbl]['embarques'] : 0;
            $desHora[] = isset($lineHourAgg[$lKey][$hLbl]) ? (int)$lineHourAgg[$lKey][$hLbl]['desembarques'] : 0;
            if (isset($lineHourAgg[$lKey][$hLbl]) && $lineHourAgg[$lKey][$hLbl]['totalViagens'] > 0) {
                $ocupHora[] = round($lineHourAgg[$lKey][$hLbl]['somaOcupacao'] / $lineHourAgg[$lKey][$hLbl]['totalViagens'], 1);
            } else {
                $ocupHora[] = 0;
            }
        }
        $linhasDatasets[] = [
            'idLinha'          => $fLine['idLinha'],
            'numero'           => $fLine['numero'],
            'descricao'        => $fLine['descricao'],
            'label'            => $fLine['fullLabel'],
            'passageiros'      => $paxHora,
            'ocupacao'         => $ocupHora,
            'embarques'        => $embHora,
            'desembarques'     => $desHora,
            'totalPassageiros' => $fLine['passageiros'],
            'ocupacaoMedia'    => isset($fLine['ocupacaoMedia']) ? $fLine['ocupacaoMedia'] : 0
        ];
    }

    $chartDataPayload['horas']['labels'] = $horasLabelsList;
    $chartDataPayload['horas']['passageiros'] = array_values(array_column(array_values($horasCompletas), 'passageiros'));
    $chartDataPayload['horas']['embarques'] = array_values(array_column(array_values($horasCompletas), 'embarques'));
    $chartDataPayload['horas']['desembarques'] = array_values(array_column(array_values($horasCompletas), 'desembarques'));
    $chartDataPayload['horas']['linhasDatasets'] = $linhasDatasets;
} else {
    if (!empty($filtroLinhasComparar)) {
        $fallbackBarLines = [];
        foreach ($filtroLinhasComparar as $idLC) {
            $foundL = null;
            foreach ($linhasDisponiveis as $ld) {
                if ((int)$ld['idLinha'] === (int)$idLC) {
                    $foundL = $ld;
                    break;
                }
            }
            $cod = $foundL && !empty($foundL['numero']) ? trim($foundL['numero']) : ('Linha #' . $idLC);
            $desc = $foundL ? trim(!empty($foundL['descricao']) ? $foundL['descricao'] : (!empty($foundL['linha']) ? $foundL['linha'] : '')) : '';
            $fallbackBarLines[] = [
                'idLinha'      => $idLC,
                'numero'       => $cod,
                'descricao'    => $desc,
                'fullLabel'    => $cod . ($desc !== '' ? ' - ' . $desc : ''),
                'passageiros'  => 0,
                'embarques'    => 0,
                'desembarques' => 0
            ];
        }
        $chartDataPayload['linhas']['labels'] = array_values(array_column($fallbackBarLines, 'numero'));
        $chartDataPayload['linhas']['fullLabels'] = array_values(array_column($fallbackBarLines, 'fullLabel'));
        $chartDataPayload['linhas']['passageiros'] = array_values(array_column($fallbackBarLines, 'passageiros'));
        $chartDataPayload['linhas']['ocupacao'] = array_fill(0, count($fallbackBarLines), 0);
        $chartDataPayload['linhas']['embarques'] = array_values(array_column($fallbackBarLines, 'embarques'));
        $chartDataPayload['linhas']['desembarques'] = array_values(array_column($fallbackBarLines, 'desembarques'));

        $horasDefault = ['06:00', '07:00', '08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00', '20:00', '21:00', '22:00'];
        $chartDataPayload['horas']['labels'] = $horasDefault;
        $chartDataPayload['horas']['passageiros'] = array_fill(0, count($horasDefault), 0);
        $chartDataPayload['horas']['embarques'] = array_fill(0, count($horasDefault), 0);
        $chartDataPayload['horas']['desembarques'] = array_fill(0, count($horasDefault), 0);
        $chartDataPayload['horas']['linhasDatasets'] = [];
        foreach ($fallbackBarLines as $fb) {
            $chartDataPayload['horas']['linhasDatasets'][] = [
                'idLinha'          => $fb['idLinha'],
                'numero'           => $fb['numero'],
                'descricao'        => $fb['descricao'],
                'label'            => $fb['fullLabel'],
                'passageiros'      => array_fill(0, count($horasDefault), 0),
                'embarques'        => array_fill(0, count($horasDefault), 0),
                'desembarques'     => array_fill(0, count($horasDefault), 0),
                'totalPassageiros' => 0
            ];
        }
    }
}

// Buscar opções para o formulário de início de contagem (se ainda não carregadas)
if (empty($linhasDisponiveis)) {
    try {
        $stmtL = $pdo->query("SELECT idLinha, numero, descricao, linha FROM cb_linha WHERE ativo = 1 ORDER BY numero, descricao");
        if ($stmtL) $linhasDisponiveis = $stmtL->fetchAll();
    } catch (\Exception $e) {}
}

$veiculosDisponiveis = [];
try {
    $vTableInit = cbGetVeiculoTable($pdo);
    $stmtV = $pdo->query("
        SELECT v.*, COALESCE(e.nome, e.nomeEmpresa, 'S/ Empresa') as empresaNome 
        FROM `$vTableInit` v 
        LEFT JOIN cb_empresa e ON v.idEmpresa = e.idEmpresa 
        WHERE v.ativo = 1 
        ORDER BY v.prefixo
    ");
    if ($stmtV) $veiculosDisponiveis = $stmtV->fetchAll();
} catch (\Exception $e) {}

// Veículos selecionados especificamente para a sessão ativa de contagem
$isModoNaoInformadoSessao = ($sessaoAtiva && cbIsModoNaoInformado($sessaoAtiva['idContagem']));
$contagemInformadaSessao = ($sessaoAtiva && (!empty($_SESSION['cb_contagem_informada'][(int)$sessaoAtiva['idContagem']]) || (int)$sessaoAtiva['totalPassageiros'] > 0));
$veiculosSessao = [];
if ($sessaoAtiva) {
    $idsVeiculosSessao = [];
    if (!empty($sessaoAtiva['veiculosSelecionados'])) {
        $partesIds = explode(',', (string)$sessaoAtiva['veiculosSelecionados']);
        foreach ($partesIds as $pid) {
            $pidInt = (int)trim($pid);
            if ($pidInt > 0 && !in_array($pidInt, $idsVeiculosSessao)) {
                $idsVeiculosSessao[] = $pidInt;
            }
        }
    }
    if (!empty($sessaoAtiva['idVeiculo']) && !in_array((int)$sessaoAtiva['idVeiculo'], $idsVeiculosSessao)) {
        $incluirAtivo = true;
        if ($isModoNaoInformadoSessao) {
            try {
                $stmtJaContadoSess = $pdo->prepare("
                    SELECT 1 FROM cb_contagem ct
                    JOIN cb_veiculoPesquisado vp ON ct.idVeiculoPesquisado = vp.idVeiculoPesquisado
                    WHERE vp.idPesquisaPesquisador = ? AND vp.idVeiculo = ? AND ct.quantidade >= 0
                    LIMIT 1
                ");
                $stmtJaContadoSess->execute([(int)$sessaoAtiva['idPesquisaPesquisador'], $sessaoAtiva['idVeiculo']]);
                if ($stmtJaContadoSess->fetchColumn()) {
                    $incluirAtivo = false;
                }
            } catch (\Exception $e) {}
        }
        if ($incluirAtivo) {
            $idsVeiculosSessao[] = (int)$sessaoAtiva['idVeiculo'];
        }
    }

    if (!empty($idsVeiculosSessao)) {
        foreach ($veiculosDisponiveis as $v) {
            if (in_array((int)$v['idVeiculo'], $idsVeiculosSessao)) {
                $veiculosSessao[] = $v;
            }
        }
    }
}

$locaisDisponiveis = [];
try {
    $stmtLoc = $pdo->query("SELECT idLocal, local, regiao FROM cb_locais WHERE COALESCE(ativo, 1) = 1 ORDER BY local");
    if ($stmtLoc) $locaisDisponiveis = $stmtLoc->fetchAll();
} catch (\Exception $e) {}

if (empty($empresasDisponiveis)) {
    try {
        $stmtEmpFallback = $pdo->query("SELECT idEmpresa, COALESCE(NULLIF(nome, ''), NULLIF(nomeEmpresa, ''), 'Empresa') as nome FROM `$targetEmpTable` ORDER BY nome");
        if ($stmtEmpFallback) $empresasDisponiveis = $stmtEmpFallback->fetchAll();
    } catch (\Exception $e) {}
}

$pesqPeriodoMin = '';
$pesqPeriodoMax = '';
if ($filtroPesquisa > 0) {
    try {
        $stmtPInfo = $pdo->prepare("SELECT idPesquisa, tipoTransporte, DATE(dataInicio) as dIni, DATE(dataFim) as dFim FROM cb_pesquisa WHERE idPesquisa = ? LIMIT 1");
        $stmtPInfo->execute([$filtroPesquisa]);
        $pInfoFilt = $stmtPInfo->fetch(PDO::FETCH_ASSOC);
        if ($pInfoFilt) {
            // 1. Linhas da pesquisa
            $stmtPL = $pdo->prepare("SELECT l.idLinha, l.numero, l.descricao, l.linha FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ? AND l.ativo = 1 ORDER BY l.numero, l.descricao");
            $stmtPL->execute([$filtroPesquisa]);
            $linhasPesqFilt = $stmtPL->fetchAll();
            if (empty($linhasPesqFilt)) {
                $stmtPL2 = $pdo->prepare("SELECT DISTINCT l.idLinha, l.numero, l.descricao, l.linha FROM cb_pesquisa_pesquisador pp JOIN cb_linha l ON pp.idLinha = l.idLinha WHERE pp.idPesquisa = ? AND l.ativo = 1 ORDER BY l.numero, l.descricao");
                $stmtPL2->execute([$filtroPesquisa]);
                $linhasPesqFilt = $stmtPL2->fetchAll();
            }
            $linhasDisponiveis = $linhasPesqFilt;
            $idsLinhasValidas = array_map(function($x) { return (int)$x['idLinha']; }, $linhasDisponiveis);
            if ($filtroLinha > 0 && !in_array($filtroLinha, $idsLinhasValidas, true)) {
                $filtroLinha = 0;
            }

            // 1.5. Empresas da pesquisa (pelas linhas ou veículos vinculados)
            if (!empty($empresasDisponiveis)) {
                $vTblFiltEmp = cbGetVeiculoTable($pdo);
                $stmtPEmp = $pdo->prepare("
                    SELECT DISTINCT l.idEmpresa FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ? AND l.idEmpresa > 0
                    UNION
                    SELECT DISTINCT l.idEmpresa FROM cb_pesquisa_pesquisador pp JOIN cb_linha l ON pp.idLinha = l.idLinha WHERE pp.idPesquisa = ? AND l.idEmpresa > 0
                    UNION
                    SELECT DISTINCT v.idEmpresa FROM cb_veiculoPesquisado vp JOIN cb_pesquisa_pesquisador pp ON vp.idPesquisaPesquisador = pp.idPesquisaPesquisador JOIN `$vTblFiltEmp` v ON vp.idVeiculo = v.idVeiculo WHERE pp.idPesquisa = ? AND v.idEmpresa > 0
                ");
                $stmtPEmp->execute([$filtroPesquisa, $filtroPesquisa, $filtroPesquisa]);
                $idsEmpPesq = array_flip(array_map('intval', $stmtPEmp->fetchAll(PDO::FETCH_COLUMN)));
                if (!empty($idsEmpPesq)) {
                    $empresasDisponiveis = array_values(array_filter($empresasDisponiveis, function($emp) use ($idsEmpPesq) {
                        return isset($idsEmpPesq[(int)$emp['idEmpresa']]);
                    }));
                    if ($filtroEmpresa > 0 && !isset($idsEmpPesq[$filtroEmpresa])) {
                        $filtroEmpresa = 0;
                    }
                }
            }

            // 2. Locais da pesquisa
            $stmtPLoc = $pdo->prepare("SELECT loc.idLocal, loc.local, loc.regiao FROM cb_pesquisa_locais ploc JOIN cb_locais loc ON ploc.idLocal = loc.idLocal WHERE ploc.idPesquisa = ? AND COALESCE(loc.ativo, 1) = 1 ORDER BY loc.local");
            $stmtPLoc->execute([$filtroPesquisa]);
            $locaisPesqFilt = $stmtPLoc->fetchAll();
            if (empty($locaisPesqFilt)) {
                $stmtPLoc2 = $pdo->prepare("SELECT DISTINCT loc.idLocal, loc.local, loc.regiao FROM cb_pesquisa_pesquisador pp JOIN cb_locais loc ON pp.idLocal = loc.idLocal WHERE pp.idPesquisa = ? AND COALESCE(loc.ativo, 1) = 1 ORDER BY loc.local");
                $stmtPLoc2->execute([$filtroPesquisa]);
                $locaisPesqFilt = $stmtPLoc2->fetchAll();
            }
            $locaisDisponiveis = $locaisPesqFilt;
            $idsLocaisValidos = array_map(function($x) { return (int)$x['idLocal']; }, $locaisDisponiveis);
            if ($filtroLocal > 0 && !in_array($filtroLocal, $idsLocaisValidos, true)) {
                $filtroLocal = 0;
            }

            // 3. Veículos da pesquisa
            $idsVeicPesq = [];
            $stmtPV = $pdo->prepare("SELECT DISTINCT vp.idVeiculo FROM cb_veiculoPesquisado vp JOIN cb_pesquisa_pesquisador pp ON vp.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE pp.idPesquisa = ? AND vp.idVeiculo > 0");
            $stmtPV->execute([$filtroPesquisa]);
            foreach ($stmtPV->fetchAll(PDO::FETCH_COLUMN) as $vidP) {
                $idsVeicPesq[(int)$vidP] = true;
            }
            if (!empty($idsVeicPesq)) {
                $veiculosDisponiveis = array_values(array_filter($veiculosDisponiveis, function($v) use ($idsVeicPesq) {
                    return isset($idsVeicPesq[(int)$v['idVeiculo']]);
                }));
            } elseif (!empty($pInfoFilt['tipoTransporte'])) {
                $tpFilt = $pInfoFilt['tipoTransporte'];
                $veiculosDisponiveis = array_values(array_filter($veiculosDisponiveis, function($v) use ($tpFilt) {
                    return veiculoCorrespondeTipoTransporte($v['prefixo'] ?? '', $tpFilt);
                }));
            }
            $idsVeicValidos = array_map(function($x) { return (int)$x['idVeiculo']; }, $veiculosDisponiveis);
            if ($filtroVeiculo > 0 && !in_array($filtroVeiculo, $idsVeicValidos, true)) {
                $filtroVeiculo = 0;
            }

            // 4. Período (data mínima e máxima) da pesquisa
            $stmtPDt = $pdo->prepare("SELECT MIN(DATE(ct.dataHora)) as minDt, MAX(DATE(ct.dataHora)) as maxDt FROM cb_contagem ct JOIN cb_veiculoPesquisado vp ON ct.idVeiculoPesquisado = vp.idVeiculoPesquisado JOIN cb_pesquisa_pesquisador pp ON vp.idPesquisaPesquisador = pp.idPesquisaPesquisador WHERE pp.idPesquisa = ?");
            $stmtPDt->execute([$filtroPesquisa]);
            $pDtRow = $stmtPDt->fetch(PDO::FETCH_ASSOC);
            $datasMin = array_filter([$pInfoFilt['dIni'] ?? '', $pDtRow['minDt'] ?? '']);
            $datasMax = array_filter([$pInfoFilt['dFim'] ?? '', $pDtRow['maxDt'] ?? '']);
            if (!empty($datasMin)) $pesqPeriodoMin = min($datasMin);
            if (!empty($datasMax)) $pesqPeriodoMax = max($datasMax);
            if ($pesqPeriodoMin !== '' && $pesqPeriodoMax !== '' && $pesqPeriodoMax < $pesqPeriodoMin) {
                $pesqPeriodoMax = $pesqPeriodoMin;
            }

            // 5. Pesquisadores vinculados à pesquisa
            if (!empty($usuariosPesquisadores)) {
                $stmtPU = $pdo->prepare("SELECT idUsuario FROM cb_pesquisa_usuarios WHERE idPesquisa = ? UNION SELECT DISTINCT idUsuario FROM cb_pesquisa_pesquisador WHERE idPesquisa = ?");
                $stmtPU->execute([$filtroPesquisa, $filtroPesquisa]);
                $idsUsrPesq = array_flip(array_map('intval', $stmtPU->fetchAll(PDO::FETCH_COLUMN)));
                $usuariosPesquisadores = array_values(array_filter($usuariosPesquisadores, function($u) use ($idsUsrPesq) {
                    return isset($idsUsrPesq[(int)$u['idusuarios']]);
                }));
            }
        }
    } catch (\Exception $exFiltP) {}
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>contaBuzu — Contador & Histórico de Passageiros</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2"></script>
    <style>
        @keyframes pulseDotObs {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.75); }
            70% { transform: scale(1.18); box-shadow: 0 0 0 7px rgba(239, 68, 68, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
        }
        .badge-dot-obs {
            display: inline-block;
            z-index: 5;
            pointer-events: none;
        }
        .btn-edit-dash-row:hover {
            background: #eff6ff !important;
            border-color: #2563eb !important;
            transform: translateY(-1px);
        }
        .btn-obs-sessao:hover {
            background: #e2e8f0 !important;
            transform: translateY(-1px);
        }
        #modalObservacaoSessao.active,
        #modalEdicaoDashboard.active,
        #modalConfirmarEdicaoDash.active,
        #modalFiltrosAvancadosGrafico.active {
            display: flex !important;
        }
        .cb-chart-tab-btn {
            padding: 8px 14px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.82rem;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .cb-chart-tab-btn:hover {
            background: #f1f5f9;
            color: #1e293b;
        }
        .cb-chart-tab-btn.active {
            background: #2563eb !important;
            color: #ffffff !important;
            border-color: #2563eb !important;
            box-shadow: 0 2px 6px rgba(37,99,235,0.25);
        }
    </style>
</head>
<body style="padding-bottom: 60px;">

    <div class="dashboard-container" style="max-width: 1920px; width: 98%; margin: 16px auto; padding: 0 12px;">
        <div class="dashboard-card">

            <!-- Header da Aplicação -->
            <div class="dashboard-header" style="flex-wrap: wrap;">
                <div class="dashboard-user">
                    <div class="user-avatar">
                        <?php echo htmlspecialchars($initials); ?>
                    </div>
                    <div class="user-info">
                        <h2><?php echo htmlspecialchars($loggedNome); ?></h2>
                        <?php
                            $roleLabel = 'Pesquisador';
                            if ($isAdmin) {
                                $roleLabel = 'Administrador';
                            } elseif ($isGerente) {
                                $roleLabel = 'Coordenador';
                            } elseif (!empty($loggedCargo)) {
                                $roleLabel = htmlspecialchars($loggedCargo);
                            }
                        ?>
                        <p>@<?php echo htmlspecialchars($loggedLogin); ?> • <?php echo $roleLabel; ?></p>
                    </div>
                </div>

                <div class="header-right-actions" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                    
                    <!-- Relógio Digital em Tempo Real com Opção de Exibir Data -->
                    <div class="realtime-clock-card" title="Data e Horário em Tempo Real" style="display: inline-flex; align-items: center; gap: 8px; background: #ffffff; padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 10px; font-weight: 600; font-size: 0.88rem; color: #1e293b; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                        <span class="pulse-dot" style="width: 8px; height: 8px; background: #22c55e; border-radius: 50%; display: inline-block;"></span>
                        <span id="realtime-clock"><?php echo date('H:i:s'); ?></span>
                        <button type="button" onclick="toggleDateInClock()" id="btn-toggle-date" title="Alternar exibição da data junto ao horário" style="background: #fee2e2; border: 1px solid #fecaca; border-radius: 6px; padding: 3px 8px; font-size: 0.75rem; cursor: pointer; color: #991b1b; font-weight: 600; font-family: inherit; transition: all 0.2s;">
                            📅 Data: OFF
                        </button>
                    </div>

                    <?php if ($isGerente || $isAdmin): ?>
                        <a href="painel_pesquisas.php" class="btn-pesquisas-link" style="text-decoration: none; display: inline-flex; align-items: center; gap: 6px; font-weight: 700; color: #1d4ed8; background-color: #eff6ff; padding: 9px 14px; border: 1.5px solid #bfdbfe; border-radius: 10px; font-size: 0.88rem; transition: all 0.2s;" onmouseover="this.style.backgroundColor='#dbeafe';" onmouseout="this.style.backgroundColor='#eff6ff';">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25ZM6.75 12h.008v.008H6.75V12Zm0 3h.008v.008H6.75V15Zm0 3h.008v.008H6.75V18Z" />
                            </svg>
                            Ver Pesquisas
                        </a>
                    <?php endif; ?>

                    <?php if ($isAdmin): ?>
                        <a href="admin_panel.php" class="btn-admin-link" style="text-decoration: none; display: inline-flex; align-items: center; gap: 6px; font-weight: 600; color: #7c3aed; background-color: #faf5ff; padding: 9px 14px; border: 1px solid #f3e8ff; border-radius: 10px; font-size: 0.88rem;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.43l-1.003.828c-.293.241-.438.613-.43.992a7.723 7.723 0 0 1 0 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.43l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 0 1 0-.255c.007-.378-.138-.75-.43-.991l-1.004-.827a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.28Z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                            </svg>
                            Painel Admin
                        </a>
                    <?php endif; ?>

                    <a href="logout.php" class="btn-logout" style="text-decoration: none; padding: 9px 14px; border-radius: 10px;">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15M12 9l-3 3m0 0 3 3m-3-3h12.75" />
                        </svg>
                        Sair
                    </a>
                </div>

                <!-- Controles Mobile (Relógio Compacto + Botão Menu Hamburguer) - Oculto no Desktop -->
                <div class="cb-mobile-header-controls cb-mobile-only">
                    <div class="cb-mobile-clock-mini" onclick="toggleDateInClock()" title="Toque para alternar data/hora">
                        <span class="pulse-dot" style="width: 7px; height: 7px; background: #22c55e; border-radius: 50%; display: inline-block;"></span>
                        <span id="realtime-clock-mobile"><?php echo date('H:i'); ?></span>
                    </div>
                    <button type="button" class="cb-hamburger-btn" id="cb-hamburger-trigger" onclick="toggleMobileDrawer()" aria-label="Abrir Menu de Navegação">
                        <span class="cb-hamburger-line"></span>
                        <span class="cb-hamburger-line"></span>
                        <span class="cb-hamburger-line"></span>
                    </button>
                </div>
            </div>

            <!-- Navegação de Abas do Usuário -->
            <?php
                $hasDashFilterParams = ($visaoAtiva === 'graficos' || isset($_GET['data_inicio']) || isset($_GET['data_fim']) || isset($_GET['hora_inicio']) || isset($_GET['hora_fim']) || isset($_GET['idPesquisa']) || isset($_GET['idEmpresa']) || isset($_GET['idLinha']) || isset($_GET['idVeiculo']) || isset($_GET['idLocal']) || isset($_GET['tipoOperacao']) || isset($_GET['idUsuario']) || (isset($_GET['tab']) && $_GET['tab'] === 'historico'));
                $isDashActiveTab = ($isVisualizador || $isSupervisor || $hasDashFilterParams || ($isAdmin && !$sessaoAtiva && $_SERVER['REQUEST_METHOD'] !== 'POST' && (!isset($_GET['tab']) || $_GET['tab'] !== 'contador')));
            ?>
            <div class="tabs-navigation" style="margin: 20px 24px 0;">
                <?php if (!$isVisualizador && !$isSupervisor): ?>
                <button type="button" class="tab-btn <?php echo !$isDashActiveTab ? 'active' : ''; ?>" id="btn-tab-contador" onclick="switchUserTab('tab-contador', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                    </svg>
                    Painel de Contagem
                </button>
                <?php endif; ?>
                <button type="button" class="tab-btn <?php echo $isDashActiveTab ? 'active' : ''; ?>" id="btn-tab-historico" onclick="switchUserTab('tab-historico', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
                    </svg>
                    Dashboard <span class="tab-badge"><?php echo $totalSessoesUsuario; ?></span>
                </button>
            </div>

            <!-- Alertas e Notificações -->
            <div class="dashboard-alerts-wrapper" style="padding: 0 24px;">
                <?php if ($mensagemSucesso): ?>
                    <div class="alert alert-success" style="margin-top: 16px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="20" height="20">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                            </svg>
                            <span><?php echo htmlspecialchars($mensagemSucesso); ?></span>
                        </div>
                        <?php if (!$sessaoAtiva && !empty($sessaoRecemEncerrada)): ?>
                            <form method="POST" action="index.php" style="margin: 0;">
                                <input type="hidden" name="action" value="retomar_pesquisa_encerrada">
                                <input type="hidden" name="idPesquisaPesquisador" value="<?php echo (int)$sessaoRecemEncerrada['idPesquisaPesquisador']; ?>">
                                <button type="submit" style="background: #0f766e; color: #ffffff; border: none; padding: 8px 14px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(15,118,110,0.25);">
                                    <span>↩️ Voltar para "<?php echo htmlspecialchars($sessaoRecemEncerrada['nome']); ?>"</span>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($mensagemErro): ?>
                    <div class="alert alert-danger" style="margin-top: 16px;">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="20" height="20">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0zm-9 3.75h.008v.008H12v-.008z" />
                        </svg>
                        <span><?php echo htmlspecialchars($mensagemErro); ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ÁREA PRINCIPAL DA APLICAÇÃO -->
            <div class="dashboard-main-area" style="padding: 20px 14px;">
                
                <!-- ABA 1: PAINEL DO CONTADOR (SESSÃO ATIVA OU NOVO INÍCIO) -->
                <?php if (!$isVisualizador && !$isSupervisor): ?>
                <div id="user-tab-contador" class="user-tab-content" style="display: <?php echo !$isDashActiveTab ? 'block' : 'none'; ?>;">
                    <?php if (!$sessaoAtiva): ?>
                        <?php
                            $h = (int)date('H');
                            if ($h >= 5 && $h < 12) {
                                $turnoAtual = 'Matutino';
                            } elseif ($h >= 12 && $h < 18) {
                                $turnoAtual = 'Vespertino';
                            } else {
                                $turnoAtual = 'Noturno';
                            }
                        ?>
                        <!-- POPUP DE AVISO: SELEÇÕES PENDENTES NO TOPO DA TELA -->
                        <div id="popup-selecoes-pendentes-topo" style="display: none; position: fixed; top: 24px; left: 50%; transform: translateX(-50%); z-index: 999999; width: 92%; max-width: 420px; background: #ffffff; border: 1.5px solid #fed7aa; border-left: 6px solid #ea580c; border-radius: 14px; box-shadow: 0 20px 40px -10px rgba(0, 0, 0, 0.25), 0 0 0 1px rgba(234, 88, 12, 0.08); padding: 14px 18px; transition: all 0.3s ease;">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px;">
                                <div style="display: flex; align-items: center; gap: 12px;">
                                    <div style="width: 36px; height: 36px; border-radius: 10px; background: #fff7ed; display: flex; align-items: center; justify-content: center; flex-shrink: 0; border: 1px solid #ffedd5;">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#ea580c" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                                            <circle cx="12" cy="12" r="10"></circle>
                                            <line x1="12" y1="8" x2="12" y2="12"></line>
                                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                                        </svg>
                                    </div>
                                    <div style="font-weight: 800; font-size: 0.98rem; color: #9a3412;">Seleções obrigatórias pendentes</div>
                                </div>
                                <button type="button" onclick="fecharPopupSelecoesPendentes()" style="background: none; border: none; font-size: 1.4rem; color: #94a3b8; cursor: pointer; padding: 2px 6px; line-height: 1; border-radius: 6px; transition: color 0.15s;" onmouseover="this.style.color='#ea580c'" onmouseout="this.style.color='#94a3b8'">&times;</button>
                            </div>
                        </div>

                        <?php if ($isAdmin): ?>
                            <?php
                                $adminModoInicial = (isset($_GET['modo']) && $_GET['modo'] === 'pesquisador') ? 'pesquisador' : 'gerente';
                                if (isset($_POST['action']) && in_array($_POST['action'], ['sair_sessao_contagem', 'iniciar_contagem', 'retomar_pesquisa_encerrada'])) {
                                    $adminModoInicial = 'pesquisador';
                                }
                            ?>
                            <div id="admin-painel-mode-switcher" style="display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap; align-items: center; background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 10px 14px;">
                                <span style="font-size: 0.82rem; font-weight: 800; color: #475569; margin-right: 4px;">Modo no Painel:</span>
                                <button type="button" id="btn-admin-modo-gerente" onclick="cbAlternarModoPainelAdmin('gerente')" style="padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer; border: 1.5px solid <?php echo ($adminModoInicial === 'gerente') ? '#0054A6' : '#cbd5e1'; ?>; background: <?php echo ($adminModoInicial === 'gerente') ? '#0054A6' : '#ffffff'; ?>; color: <?php echo ($adminModoInicial === 'gerente') ? '#ffffff' : '#475569'; ?>; display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s ease;">
                                    📋 Criar Nova Pesquisa (Coordenador)
                                </button>
                                <button type="button" id="btn-admin-modo-pesquisador" onclick="cbAlternarModoPainelAdmin('pesquisador')" style="padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer; border: 1.5px solid <?php echo ($adminModoInicial === 'pesquisador') ? '#15803d' : '#cbd5e1'; ?>; background: <?php echo ($adminModoInicial === 'pesquisador') ? '#15803d' : '#ffffff'; ?>; color: <?php echo ($adminModoInicial === 'pesquisador') ? '#ffffff' : '#475569'; ?>; display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s ease;">
                                    ⏱️ Iniciar Contagem (Pesquisador)
                                </button>
                            </div>
                        <?php endif; ?>

                        <?php if ($isGerente || $isAdmin): ?>
                        <?php if ($isAdmin): ?>
                        <div id="admin-wrap-criar-pesquisa" style="display: <?php echo ($adminModoInicial === 'gerente') ? 'block' : 'none'; ?>;">
                        <?php endif; ?>

                        <!-- ======================================================== -->
                        <!-- FORMULÁRIO DO GERENTE: CRIAR PESQUISA DE CAMPO           -->
                        <!-- (O gerente NÃO realiza contagem, ele cria a pesquisa)    -->
                        <!-- ======================================================== -->
                        <form method="POST" action="index.php" id="form-criar-pesquisa-gerente" autocomplete="off">
                            <input type="hidden" name="action" value="criar_pesquisa_gerente">
                            <input type="hidden" name="viagem" id="gerente_input_viagem" value="">
                            <input type="hidden" name="tipoTransporte" id="gerente_input_tipoTransporte" value="stco">
                            <input type="hidden" name="modoContagem" id="gerente_input_modoContagem" value="livre">

                            <!-- Resumo Compacto de Dados no Mobile -->
                            <div class="cb-mobile-dados-toggle cb-mobile-only">
                                <div class="cb-dados-summary" onclick="toggleMobileDadosCard('gerente')" style="flex: 1; cursor: pointer;">
                                    <span>👔 Gestor: <?php echo htmlspecialchars($loggedNome); ?></span>
                                    <span id="cb-mobile-dados-arrow-gerente" style="color: #64748b; font-size: 0.78rem; margin-left: 2px;">▾</span>
                                </div>
                                <div style="display: inline-flex; align-items: center; gap: 4px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 3px 8px; position: relative;">
                                    <span style="font-size: 0.82rem; pointer-events: none;">☀️</span>
                                    <select id="select_iniciar_turno_mobile_gerente" onchange="syncMobileTurnoSelect(this.value, 'gerente')" style="appearance: none; -webkit-appearance: none; -moz-appearance: none; background: transparent; border: none; outline: none; font-weight: 800; font-size: 0.8rem; color: #0054A6; padding-right: 14px; cursor: pointer;">
                                        <option value="Matutino" <?php echo ($turnoAtual === 'Matutino') ? 'selected' : ''; ?>>Matutino</option>
                                        <option value="Vespertino" <?php echo ($turnoAtual === 'Vespertino') ? 'selected' : ''; ?>>Vespertino</option>
                                        <option value="Noturno" <?php echo ($turnoAtual === 'Noturno') ? 'selected' : ''; ?>>Noturno</option>
                                    </select>
                                    <span style="position: absolute; right: 6px; top: 50%; transform: translateY(-50%); color: #0054A6; font-size: 0.75rem; pointer-events: none;">▾</span>
                                </div>
                            </div>

                            <div class="panel-layout-grid">
                                <!-- ESQUERDA: DADOS -->
                                <div class="panel-card-column cb-mobile-collapsed" id="cb-dados-card-col-gerente">
                                    <div class="panel-card">
                                        <div class="panel-card-header">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                            </svg>
                                            <span>Dados</span>
                                        </div>
                                        <div class="panel-card-body">
                                            <!-- Gestor -->
                                            <div class="read-only-row">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                                        <circle cx="12" cy="7" r="4"></circle>
                                                    </svg>
                                                    <span>Gestor</span>
                                                </div>
                                                <div class="read-only-value">
                                                    <strong class="highlight-bold"><?php echo htmlspecialchars($loggedNome); ?></strong>
                                                    <span style="font-size: 0.72rem; background: #eff6ff; color: #1d4ed8; padding: 2px 6px; border-radius: 4px; font-weight: 700; margin-left: 4px;"><?php echo $isAdmin ? 'Administrador' : 'Gerente'; ?></span>
                                                </div>
                                            </div>

                                            <!-- Data -->
                                            <div class="read-only-row">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                                        <line x1="16" y1="2" x2="16" y2="6"></line>
                                                        <line x1="8" y1="2" x2="8" y2="6"></line>
                                                        <line x1="3" y1="10" x2="21" y2="10"></line>
                                                    </svg>
                                                    <span>Data</span>
                                                </div>
                                                <div class="read-only-value">
                                                    <strong class="highlight-bold" id="panel-read-date-gerente"><?php echo date('d/m/Y'); ?></strong>
                                                </div>
                                            </div>

                                            <!-- Hora de inicio -->
                                            <div class="read-only-row">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <circle cx="12" cy="12" r="10"></circle>
                                                        <polyline points="12 6 12 12 16 14"></polyline>
                                                    </svg>
                                                    <span>Hora de Início</span>
                                                </div>
                                                <div class="read-only-value">
                                                    <strong class="highlight-bold" id="panel-read-time-gerente"><?php echo date('H:i'); ?></strong>
                                                </div>
                                            </div>

                                            <!-- Turno (Editável) -->
                                            <div class="read-only-row" style="align-items: center;">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <circle cx="12" cy="12" r="5"></circle>
                                                        <line x1="12" y1="1" x2="12" y2="3"></line>
                                                        <line x1="12" y1="21" x2="12" y2="23"></line>
                                                        <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
                                                        <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
                                                        <line x1="1" y1="12" x2="3" y2="12"></line>
                                                        <line x1="21" y1="12" x2="23" y2="12"></line>
                                                        <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
                                                        <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
                                                    </svg>
                                                    <span>Turno</span>
                                                </div>
                                                <div class="read-only-value" style="display: flex; align-items: center; gap: 6px;">
                                                    <select name="turno" id="select_iniciar_turno_gerente" style="background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 4px 10px; font-weight: 700; font-size: 0.88rem; color: #000000; cursor: pointer; outline: none; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
                                                        <option value="Matutino" <?php echo ($turnoAtual === 'Matutino') ? 'selected' : ''; ?>>Matutino</option>
                                                        <option value="Vespertino" <?php echo ($turnoAtual === 'Vespertino') ? 'selected' : ''; ?>>Vespertino</option>
                                                        <option value="Noturno" <?php echo ($turnoAtual === 'Noturno') ? 'selected' : ''; ?>>Noturno</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- DIREITA: CONFIGURAÇÕES DA PESQUISA (GERENTE) -->
                                <div class="panel-card-column">
                                    <div class="panel-card panel-card-overflow-visible">
                                        <div class="panel-card-header">
                                            <div style="display: flex; align-items: center; gap: 8px;">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                    <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>
                                                </svg>
                                                <span>Nova Pesquisa de Campo</span>
                                            </div>
                                        </div>
                                        <div class="panel-card-body">

                                            <!-- 1. NOME DA PESQUISA -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <label class="form-label-custom">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                        <polyline points="14 2 14 8 20 8"></polyline>
                                                        <line x1="16" y1="13" x2="8" y2="13"></line>
                                                        <line x1="16" y1="17" x2="8" y2="17"></line>
                                                    </svg>
                                                    <span>Nome da Pesquisa</span>
                                                    <span class="required-star">*</span>
                                                </label>
                                                <input type="text" name="nome" required placeholder="Digite o nome da pesquisa (ex: Pesquisa Linhas Alimentadoras - Estação Pirajá)" class="form-select-custom" style="font-weight: 700; font-size: 0.92rem; border: 1.5px solid #94a3b8; border-radius: 8px; padding: 10px 14px; width: 100%; box-sizing: border-box; background: #ffffff;">
                                            </div>

                                            <!-- 2. LINHAS DA PESQUISA (SELEÇÃO MÚLTIPLA COM BUSCA) -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                                                    <label class="form-label-custom" style="margin-bottom: 0;">
                                                        <span>Linhas da Pesquisa</span>
                                                        <span class="required-star">*</span>
                                                        <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Selecione uma ou mais)</span>
                                                    </label>
                                                    <input type="text" placeholder="🔍 Buscar linha..." onkeyup="cbFiltrarOpcoesGerente('gerente-linhas-box', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 140px; outline: none;">
                                                </div>
                                                <div id="gerente-linhas-box" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 130px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 6px; background: #f8fafc;">
                                                    <?php foreach ($linhasDisponiveis as $lin): ?>
                                                        <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer; user-select: none;">
                                                            <input type="checkbox" name="linhas[]" value="<?php echo $lin['idLinha']; ?>" style="accent-color: #0054A6; cursor: pointer;">
                                                            <span style="font-weight: 600;"><?php echo htmlspecialchars($lin['numero'] ?? ('Linha #' . $lin['idLinha'])); ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>

                                            <!-- 3. LOCAIS DA PESQUISA (SELEÇÃO MÚLTIPLA COM BUSCA) -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                                                    <label class="form-label-custom" style="margin-bottom: 0;">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                                                            <circle cx="12" cy="10" r="3"></circle>
                                                        </svg>
                                                        <span>Locais da Pesquisa</span>
                                                        <span class="required-star">*</span>
                                                        <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Selecione um ou mais)</span>
                                                    </label>
                                                    <input type="text" placeholder="🔍 Buscar local..." onkeyup="cbFiltrarOpcoesGerente('gerente-locais-box', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 140px; outline: none;">
                                                </div>
                                                <div id="gerente-locais-box" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 130px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                                                    <?php foreach ($locaisDisponiveis as $locItem): ?>
                                                        <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer; user-select: none;">
                                                            <input type="checkbox" name="locais[]" value="<?php echo $locItem['idLocal']; ?>" style="accent-color: #0054A6; cursor: pointer;">
                                                            <span style="font-weight: 600;" title="<?php echo htmlspecialchars($locItem['local']); ?>"><?php echo htmlspecialchars($locItem['local']); ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>

                                            <!-- 4. VIAGEM / SENTIDO -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <label class="form-label-custom">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <polygon points="3 11 22 2 13 21 11 13 3 11"></polygon>
                                                    </svg>
                                                    <span>Viagem</span>
                                                    <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Opcional)</span>
                                                </label>
                                                <div class="chips-flex-row">
                                                    <button type="button" id="gerente-chip-viagem-ida" class="chip-btn" onclick="cbSelectGerenteViagem('Ida', this)">
                                                        ➡️ Ida
                                                    </button>
                                                    <button type="button" id="gerente-chip-viagem-volta" class="chip-btn" onclick="cbSelectGerenteViagem('Volta', this)">
                                                        ⬅️ Volta
                                                    </button>
                                                    <button type="button" id="gerente-chip-viagem-livre" class="chip-btn active chip-blue" onclick="cbSelectGerenteViagem('', this)">
                                                        🔄 Livre
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- 5. TIPO DE TRANSPORTE -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <label class="form-label-custom">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <rect x="3" y="6" width="18" height="13" rx="2"></rect>
                                                        <path d="M7 6V4a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v2"></path>
                                                        <circle cx="7" cy="15" r="1"></circle>
                                                        <circle cx="17" cy="15" r="1"></circle>
                                                    </svg>
                                                    <span>Tipo de Transporte</span>
                                                    <span class="required-star">*</span>
                                                </label>
                                                <div class="chips-flex-row">
                                                    <button type="button" id="gerente-chip-transp-stco" class="chip-btn active chip-blue" onclick="cbSelectGerenteTransp('stco', this)">
                                                        🚌 STCO
                                                    </button>
                                                    <button type="button" id="gerente-chip-transp-brt" class="chip-btn" onclick="cbSelectGerenteTransp('brt', this)">
                                                        🚌 BRT
                                                    </button>
                                                    <button type="button" id="gerente-chip-transp-stec" class="chip-btn" onclick="cbSelectGerenteTransp('stec', this)">
                                                        🚌 STEC
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- 5.1. MODO DE CONTAGEM DA PESQUISA -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <label class="form-label-custom">
                                                    <span>Modo de Contagem</span>
                                                    <span class="required-star">*</span>
                                                    <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Define se o pesquisador pode escolher ou fica travado em %)</span>
                                                </label>
                                                <div class="chips-flex-row">
                                                    <button type="button" id="gerente-chip-modo-livre" class="chip-btn active chip-blue" onclick="cbSelectGerenteModoContagem('livre', this)">
                                                        🔄 Livre (% ou Quantidade)
                                                    </button>
                                                    <button type="button" id="gerente-chip-modo-percentual" class="chip-btn" onclick="cbSelectGerenteModoContagem('percentual', this)">
                                                        % Exclusivamente Percentual
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- 6. VEÍCULOS REGISTRADOS DA PESQUISA -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
                                                    <label class="form-label-custom" style="margin-bottom: 0;">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                            <rect x="3" y="6" width="18" height="13" rx="2"></rect>
                                                            <path d="M7 6V4a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v2"></path>
                                                            <circle cx="7" cy="15" r="1"></circle>
                                                            <circle cx="17" cy="15" r="1"></circle>
                                                        </svg>
                                                        <span>Veículos da Pesquisa</span>
                                                    </label>
                                                    <span id="badge-contador-veiculos" style="display: none; font-size: 0.75rem; font-weight: 700; color: #1d4ed8; background: #eff6ff; padding: 2px 8px; border-radius: 9999px; border: 1px solid #bfdbfe;">0 selecionado(s)</span>
                                                </div>

                                                <div style="display: flex; gap: 10px; margin-bottom: 10px; flex-wrap: wrap;">
                                                    <label id="gerente-card-modo-registrar" onclick="cbSelecionarModoVeiculoGerente('registrar')" style="flex: 1; min-width: 140px; display: flex; align-items: center; gap: 10px; padding: 10px 14px; border: 2px solid #cbd5e1; background: #ffffff; border-radius: 10px; cursor: pointer; transition: all 0.2s; user-select: none;">
                                                        <input type="radio" name="opcaoVeiculo" id="gerente_radio_modo_registrar" value="registrar" style="accent-color: #2563eb; width: 18px; height: 18px; cursor: pointer;">
                                                        <div>
                                                            <div style="font-weight: 700; font-size: 0.9rem; color: #1e3a8a;">Registrar</div>
                                                            <div style="font-size: 0.75rem; color: #3b82f6;">Definir veículos da pesquisa</div>
                                                        </div>
                                                    </label>

                                                    <label id="gerente-card-modo-nao-informado" onclick="cbSelecionarModoVeiculoGerente('nao_informado')" style="flex: 1; min-width: 140px; display: flex; align-items: center; gap: 10px; padding: 10px 14px; border: 2px solid #2563eb; background: #eff6ff; border-radius: 10px; cursor: pointer; transition: all 0.2s; user-select: none;">
                                                        <input type="radio" name="opcaoVeiculo" id="gerente_radio_modo_nao_informado" value="nao_informado" checked style="accent-color: #2563eb; width: 18px; height: 18px; cursor: pointer;">
                                                        <div>
                                                            <div style="font-weight: 700; font-size: 0.9rem; color: #1e3a8a;">Não informar veículo</div>
                                                            <div style="font-size: 0.75rem; color: #64748b;">Realizar sem informar veículo</div>
                                                        </div>
                                                    </label>
                                                </div>

                                                <div id="box-gerente-veiculo-registrar" style="display: none;">
                                                    <div id="container-veiculos-chips" style="display: flex; flex-wrap: wrap; gap: 8px; min-height: 44px; padding: 10px 12px; background: #f8fafc; border: 1.5px dashed #cbd5e1; border-radius: 10px; align-items: center; cursor: pointer;" onclick="openModalVeiculos()" title="Clique para abrir a seleção de veículos">
                                                        <span id="txt-sem-veiculo-hint" style="font-size: 0.82rem; color: #94a3b8; font-style: italic;">
                                                            Nenhum veículo registrado ainda. Clique aqui para escolher os veículos da pesquisa.
                                                        </span>
                                                    </div>
                                                </div>

                                                <div id="box-gerente-veiculo-nao-informado" style="display: block; padding: 11px 14px; background: #f8fafc; border-radius: 10px; border: 1.5px solid #e2e8f0; color: #64748b; font-size: 0.84rem; font-weight: 600;">
                                                    <div style="display: flex; align-items: center; gap: 8px;">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: #94a3b8; flex-shrink: 0;">
                                                            <circle cx="12" cy="12" r="10"></circle>
                                                            <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line>
                                                        </svg>
                                                        <span>Pesquisa será realizada sem informar veículo pré-registrado.</span>
                                                    </div>
                                                </div>
                                                <input type="hidden" name="veiculosSelecionados" id="input_veiculosSelecionados" value="">
                                            </div>

                                            <!-- 7. PESQUISADORES VINCULADOS -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                                                    <label class="form-label-custom" style="margin-bottom: 0;">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                            <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                                            <circle cx="9" cy="7" r="4"></circle>
                                                            <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                                                            <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                                                        </svg>
                                                        <span>Pesquisadores Vinculados</span>
                                                        <span class="required-star">*</span>
                                                        <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Somente estes poderão pesquisar)</span>
                                                    </label>
                                                    <input type="text" placeholder="🔍 Buscar usuário..." onkeyup="cbFiltrarOpcoesGerente('gerente-users-box', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 140px; outline: none;">
                                                </div>
                                                <div id="gerente-users-box" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 130px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                                                    <?php foreach ($usuariosPesquisadoresCriacao as $uItem): ?>
                                                        <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer; user-select: none;">
                                                            <input type="checkbox" name="usuarios[]" value="<?php echo $uItem['idusuarios']; ?>" <?php echo ((int)$uItem['idusuarios'] === $usuarioId) ? 'checked' : ''; ?> style="accent-color: #0054A6; cursor: pointer;">
                                                            <span style="font-weight: 600;"><?php echo htmlspecialchars($uItem['nome'] ?? $uItem['login']); ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>

                                            <!-- 8. SUPERVISORES VINCULADOS (OPCIONAL) -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                                                    <label class="form-label-custom" style="margin-bottom: 0;">
                                                        <span>Supervisores Vinculados</span>
                                                        <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Opcional — vê dashboard da pesquisa e edita observações)</span>
                                                    </label>
                                                    <input type="text" placeholder="🔍 Buscar supervisor..." onkeyup="cbFiltrarOpcoesGerente('gerente-supervisores-box', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 150px; outline: none;">
                                                </div>
                                                <div id="gerente-supervisores-box" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 110px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                                                    <?php if (empty($usuariosSupervisoresCriacao)): ?>
                                                        <span style="font-size: 0.8rem; color: #94a3b8; grid-column: 1 / -1;">Nenhum supervisor cadastrado.</span>
                                                    <?php else: ?>
                                                        <?php foreach ($usuariosSupervisoresCriacao as $supItem): ?>
                                                            <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer; user-select: none;">
                                                                <input type="checkbox" name="supervisores[]" value="<?php echo (int)$supItem['idusuarios']; ?>" style="accent-color: #b45309; cursor: pointer;">
                                                                <span style="font-weight: 600;"><?php echo htmlspecialchars($supItem['nome'] ?? $supItem['login']); ?></span>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                            <!-- 9. VISUALIZADORES VINCULADOS (OPCIONAL) -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                                                    <label class="form-label-custom" style="margin-bottom: 0;">
                                                        <span>Visualizadores Vinculados</span>
                                                        <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Opcional — define quais pesquisas o visualizador pode ver)</span>
                                                    </label>
                                                    <input type="text" placeholder="🔍 Buscar visualizador..." onkeyup="cbFiltrarOpcoesGerente('gerente-visualizadores-box', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 150px; outline: none;">
                                                </div>
                                                <div id="gerente-visualizadores-box" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 110px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                                                    <?php if (empty($usuariosVisualizadoresCriacao)): ?>
                                                        <span style="font-size: 0.8rem; color: #94a3b8; grid-column: 1 / -1;">Nenhum visualizador cadastrado.</span>
                                                    <?php else: ?>
                                                        <?php foreach ($usuariosVisualizadoresCriacao as $visItem): ?>
                                                            <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer; user-select: none;">
                                                                <input type="checkbox" name="visualizadores[]" value="<?php echo (int)$visItem['idusuarios']; ?>" style="accent-color: #0e7490; cursor: pointer;">
                                                                <span style="font-weight: 600;"><?php echo htmlspecialchars($visItem['nome'] ?? $visItem['login']); ?></span>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                            <!-- 10. OBSERVAÇÃO GERAL DA PESQUISA (OPCIONAL) -->
                                            <div class="form-group-custom" style="margin-bottom: 16px;">
                                                <label class="form-label-custom" for="gerente_input_obsGeral">
                                                    <span>Observação Geral da Pesquisa</span>
                                                    <span style="font-weight: normal; font-size: 0.78rem; color: #64748b;">(Opcional)</span>
                                                </label>
                                                <textarea name="observacaoGeral" id="gerente_input_obsGeral" rows="2" placeholder="Registre instruções ou observações gerais sobre esta pesquisa..." style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 8px 10px; font-size: 0.85rem; color: #1e293b; background: #ffffff; resize: vertical;"></textarea>
                                            </div>

                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- BOTÃO PRINCIPAL DO GERENTE: CRIAR PESQUISA -->
                            <div style="margin-top: 24px;">
                                <button type="submit" id="btn-criar-pesquisa" class="btn-iniciar-contagem-verde" style="background: linear-gradient(135deg, #0054A6, #003d7a); box-shadow: 0 4px 14px rgba(0, 84, 166, 0.35);">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path>
                                        <polyline points="17 21 17 13 7 13 7 21"></polyline>
                                        <polyline points="7 3 7 8 15 8"></polyline>
                                    </svg>
                                    <span>Criar Pesquisa</span>
                                </button>
                            </div>
                        </form>
                        <?php if ($isAdmin): ?>
                        </div>
                        <?php endif; ?>
                        <?php endif; ?>

                        <?php if (!$isGerente || $isAdmin): ?>
                        <?php if ($isAdmin): ?>
                        <div id="admin-wrap-iniciar-contagem" style="display: <?php echo ($adminModoInicial === 'pesquisador') ? 'block' : 'none'; ?>;">
                        <?php endif; ?>

                        <!-- ======================================================== -->
                        <!-- FORMULÁRIO DO PESQUISADOR: INICIAR CONTAGEM              -->
                        <!-- (Bloqueado até selecionar pesquisa; linhas/locais da pesq)-->
                        <!-- ======================================================== -->
                        <form method="POST" action="index.php" id="form-iniciar-contagem" autocomplete="off">
                            <input type="hidden" name="action" value="iniciar_contagem">
                            <input type="hidden" name="condicaoTempo" id="input_condicaoTempo" value="">
                            <input type="hidden" name="tipoTransporte" id="input_tipoTransporte" value="">
                            <input type="hidden" name="tipoContagem" id="input_tipoContagem" value="">
                            <input type="hidden" name="tipoOperacao" id="input_tipoOperacao" value="">
                            <input type="hidden" name="sentido" id="input_sentido" value="">

                            <!-- Resumo Compacto de Dados no Mobile -->
                            <div class="cb-mobile-dados-toggle cb-mobile-only">
                                <div class="cb-dados-summary" onclick="toggleMobileDadosCard()" style="flex: 1; cursor: pointer;">
                                    <span>👤 <?php echo htmlspecialchars($loggedNome); ?></span>
                                    <span id="cb-mobile-dados-arrow" style="color: #64748b; font-size: 0.78rem; margin-left: 2px;">▾</span>
                                </div>
                                <div style="display: inline-flex; align-items: center; gap: 4px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 3px 8px; position: relative;">
                                    <span style="font-size: 0.82rem; pointer-events: none;">☀️</span>
                                    <select id="select_iniciar_turno_mobile" onchange="syncMobileTurnoSelect(this.value)" style="appearance: none; -webkit-appearance: none; -moz-appearance: none; background: transparent; border: none; outline: none; font-weight: 800; font-size: 0.8rem; color: #0054A6; padding-right: 14px; cursor: pointer;">
                                        <option value="Matutino" <?php echo ($turnoAtual === 'Matutino') ? 'selected' : ''; ?>>Matutino</option>
                                        <option value="Vespertino" <?php echo ($turnoAtual === 'Vespertino') ? 'selected' : ''; ?>>Vespertino</option>
                                        <option value="Noturno" <?php echo ($turnoAtual === 'Noturno') ? 'selected' : ''; ?>>Noturno</option>
                                    </select>
                                    <span style="position: absolute; right: 6px; top: 50%; transform: translateY(-50%); color: #0054A6; font-size: 0.75rem; pointer-events: none;">▾</span>
                                </div>
                            </div>

                            <div class="panel-layout-grid">
                                <!-- ESQUERDA: DADOS -->
                                <div class="panel-card-column cb-mobile-collapsed" id="cb-dados-card-col">
                                    <div class="panel-card">
                                        <div class="panel-card-header">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                            </svg>
                                            <span>Dados</span>
                                        </div>
                                        <div class="panel-card-body">
                                            <!-- Fiscal -->
                                            <div class="read-only-row">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                                        <circle cx="12" cy="7" r="4"></circle>
                                                    </svg>
                                                    <span>Fiscal</span>
                                                </div>
                                                <div class="read-only-value">
                                                    <strong class="highlight-bold"><?php echo htmlspecialchars($loggedNome); ?></strong>
                                                </div>
                                            </div>

                                            <!-- Data -->
                                            <div class="read-only-row">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                                        <line x1="16" y1="2" x2="16" y2="6"></line>
                                                        <line x1="8" y1="2" x2="8" y2="6"></line>
                                                        <line x1="3" y1="10" x2="21" y2="10"></line>
                                                    </svg>
                                                    <span>Data</span>
                                                </div>
                                                <div class="read-only-value">
                                                    <strong class="highlight-bold" id="panel-read-date"><?php echo date('d/m/Y'); ?></strong>
                                                </div>
                                            </div>

                                            <!-- Hora de inicio -->
                                            <div class="read-only-row">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <circle cx="12" cy="12" r="10"></circle>
                                                        <polyline points="12 6 12 12 16 14"></polyline>
                                                    </svg>
                                                    <span>Hora de Início</span>
                                                </div>
                                                <div class="read-only-value">
                                                    <strong class="highlight-bold" id="panel-read-time"><?php echo date('H:i'); ?></strong>
                                                </div>
                                            </div>

                                            <!-- Turno (Editável) -->
                                            <div class="read-only-row" style="align-items: center;">
                                                <div class="read-only-label">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <circle cx="12" cy="12" r="5"></circle>
                                                        <line x1="12" y1="1" x2="12" y2="3"></line>
                                                        <line x1="12" y1="21" x2="12" y2="23"></line>
                                                        <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
                                                        <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
                                                        <line x1="1" y1="12" x2="3" y2="12"></line>
                                                        <line x1="21" y1="12" x2="23" y2="12"></line>
                                                        <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
                                                        <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
                                                    </svg>
                                                    <span>Turno</span>
                                                </div>
                                                <div class="read-only-value" style="display: flex; align-items: center; gap: 6px;">
                                                    <select name="turno" id="select_iniciar_turno" style="background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 4px 10px; font-weight: 700; font-size: 0.88rem; color: #000000; cursor: pointer; outline: none; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
                                                        <option value="Matutino" <?php echo ($turnoAtual === 'Matutino') ? 'selected' : ''; ?>>Matutino</option>
                                                        <option value="Vespertino" <?php echo ($turnoAtual === 'Vespertino') ? 'selected' : ''; ?>>Vespertino</option>
                                                        <option value="Noturno" <?php echo ($turnoAtual === 'Noturno') ? 'selected' : ''; ?>>Noturno</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- DIREITA: SELEÇÕES OBRIGATÓRIAS (PESQUISADOR) -->
                                <div class="panel-card-column">
                                    <div class="panel-card panel-card-overflow-visible">
                                        <div class="panel-card-header">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>
                                            </svg>
                                            <span>Seleções Obrigatórias</span>
                                        </div>
                                        <div class="panel-card-body">

                                            <!-- AVISO QUANDO O USUÁRIO NÃO POSSUI PESQUISAS ATRIBUÍDAS -->
                                            <?php if (empty($pesquisasDisponiveis)): ?>
                                                <div style="background: #fffbeb; border: 1.5px solid #fde68a; border-radius: 12px; padding: 14px 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 12px; color: #92400e; font-weight: 700; font-size: 0.88rem;">
                                                    <span style="font-size: 1.4rem;">⚠️</span>
                                                    <span>Você não possui pesquisas ativas atribuídas no momento. Solicite ao seu gerente a inclusão em uma pesquisa para liberar a contagem.</span>
                                                </div>
                                            <?php endif; ?>

                                            <!-- 0. SELEÇÃO DA PESQUISA CADASTRADA (OBRIGATÓRIO) -->
                                            <div class="form-group-custom" style="margin-bottom: 20px; background: #f8fafc; border: 1.5px solid #cbd5e1; border-radius: 12px; padding: 14px 16px;">
                                                <label class="form-label-custom" style="margin-bottom: 8px;">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                        <polyline points="14 2 14 8 20 8"></polyline>
                                                        <line x1="16" y1="13" x2="8" y2="13"></line>
                                                        <line x1="16" y1="17" x2="8" y2="17"></line>
                                                    </svg>
                                                    <span style="font-weight: 800; font-size: 0.95rem; color: #1e293b;">Pesquisa Cadastrada</span>
                                                    <span class="required-star">*</span>
                                                </label>

                                                <?php $soTemUmaPesquisa = (count($pesquisasDisponiveis) === 1); ?>
                                                <select name="idPesquisa" id="select_idPesquisa" required onchange="aoMudarPesquisaSelecionada(this.value)" class="form-select-custom" style="font-weight: 700; font-size: 0.92rem; border: 1.5px solid #94a3b8; border-radius: 8px; padding: 9px 12px; width: 100%; background: #ffffff; outline: none;" <?php echo empty($pesquisasDisponiveis) ? 'disabled' : ''; ?>>
                                                    <?php if (!$soTemUmaPesquisa): ?>
                                                        <option value="">-- Selecione uma Pesquisa Ativa --</option>
                                                    <?php endif; ?>
                                                    <?php foreach ($pesquisasDisponiveis as $pDisp): ?>
                                                        <option value="<?php echo $pDisp['idPesquisa']; ?>" <?php echo $soTemUmaPesquisa ? 'selected' : ''; ?>>
                                                            <?php echo htmlspecialchars($pDisp['nome'] ?? ('Pesquisa #' . $pDisp['idPesquisa'])); ?> 
                                                            (Gerente: <?php echo htmlspecialchars($pDisp['gerenteNome'] ?? 'Gerente'); ?> | Transporte: <?php echo strtoupper($pDisp['tipoTransporte'] ?? 'STCO'); ?>)
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div id="info-pesquisa-selecionada" style="margin-top: 8px; font-size: 0.82rem; color: #0284c7; font-weight: 600; display: none;"></div>
                                            </div>

                                            <!-- ======================================================== -->
                                            <!-- CONTAINER DOS CAMPOS DEPENDENTES DA PESQUISA             -->
                                            <!-- (Fica 100% bloqueado e desabilitado até selecionar pesq) -->
                                            <!-- ======================================================== -->
                                            <div id="bloco-campos-pesquisador" style="opacity: 0.45; pointer-events: none; transition: all 0.25s ease; filter: grayscale(0.2);">

                                                <!-- 1. LINHA / LOCAL (ESTRITAMENTE AS LINHAS E LOCAIS DA PESQUISA) -->
                                                <div class="form-grid-2col">
                                                    <div class="form-group-custom">
                                                        <label class="form-label-custom">
                                                            <span>Linha</span>
                                                            <span class="required-star">*</span>
                                                        </label>
                                                        <select name="idLinha" id="select_idLinha" required class="form-select-custom" style="font-weight: 700; font-size: 0.9rem; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 9px 12px; width: 100%; background: #ffffff;">
                                                            <option value="">-- Selecione primeiro a pesquisa --</option>
                                                        </select>
                                                    </div>

                                                    <div class="form-group-custom">
                                                        <label class="form-label-custom">
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                                                                <circle cx="12" cy="10" r="3"></circle>
                                                            </svg>
                                                            <span>Local</span>
                                                            <span class="required-star">*</span>
                                                        </label>
                                                        <select name="idLocal" id="select_idLocal" required class="form-select-custom" style="font-weight: 700; font-size: 0.9rem; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 9px 12px; width: 100%; background: #ffffff;">
                                                            <option value="">-- Selecione primeiro a pesquisa --</option>
                                                        </select>
                                                    </div>
                                                </div>

                                                <!-- 2. TIPO DE OPERAÇÃO -->
                                                <div class="form-group-custom" style="margin-top: 14px;">
                                                    <label class="form-label-custom">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                            <polyline points="17 1 21 5 17 9"></polyline>
                                                            <path d="M3 11V9a4 4 0 0 1 4-4h14"></path>
                                                            <polyline points="7 23 3 19 7 15"></polyline>
                                                            <path d="M21 13v2a4 4 0 0 1-4 4H3"></path>
                                                        </svg>
                                                        <span>Tipo de Operação</span>
                                                        <span class="required-star">*</span>
                                                    </label>
                                                    <div class="chips-flex-row">
                                                        <button type="button" id="chip-op-embarque" class="chip-btn" onclick="selectChip('tipoOperacao', 'embarque', this, 'chip-green')">
                                                            ↓ Embarque
                                                        </button>
                                                        <button type="button" id="chip-op-desembarque" class="chip-btn" onclick="selectChip('tipoOperacao', 'desembarque', this, 'chip-green')">
                                                            ↑ Desembarque
                                                        </button>
                                                        <button type="button" id="chip-op-ocupacao" class="chip-btn" onclick="selectChip('tipoOperacao', 'ocupacao', this, 'chip-green')">
                                                            👥 Ocupação
                                                        </button>
                                                    </div>
                                                </div>

                                                <!-- 3. TIPO DE CONTAGEM / CONDIÇÃO DO TEMPO -->
                                                <div class="form-grid-2col" style="margin-top: 14px;">
                                                    <div class="form-group-custom">
                                                        <label class="form-label-custom">
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                                <line x1="19" y1="5" x2="5" y2="19"></line>
                                                                <circle cx="6.5" cy="6.5" r="2.5"></circle>
                                                                <circle cx="17.5" cy="17.5" r="2.5"></circle>
                                                            </svg>
                                                            <span>Tipo de Contagem</span>
                                                            <span class="required-star">*</span>
                                                        </label>
                                                        <div class="chips-flex-row">
                                                            <button type="button" id="chip-percentual" class="chip-btn" onclick="selectChip('tipoContagem', 'percentual', this, 'chip-purple')">
                                                                % Percentual
                                                            </button>
                                                            <button type="button" id="chip-quantidade" class="chip-btn" onclick="selectChip('tipoContagem', 'quantidade', this, 'chip-purple')">
                                                                👥 Quantidade
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <div class="form-group-custom">
                                                        <label class="form-label-custom">
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"></path>
                                                            </svg>
                                                            <span>Condição do Tempo</span>
                                                            <span class="required-star">*</span>
                                                        </label>
                                                        <div class="chips-flex-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                                                            <button type="button" id="chip-tempo-bom" class="chip-btn" style="justify-content: center; padding: 7px 8px; font-size: 0.82rem; white-space: nowrap;" onclick="selectChip('condicaoTempo', 'bom', this, 'chip-blue')">
                                                                ☀️ Bom
                                                            </button>
                                                            <button type="button" id="chip-tempo-nublado" class="chip-btn" style="justify-content: center; padding: 7px 8px; font-size: 0.82rem; white-space: nowrap;" onclick="selectChip('condicaoTempo', 'nublado', this, 'chip-blue')">
                                                                ☁️ Nublado
                                                            </button>
                                                            <button type="button" id="chip-tempo-chuva-leve" class="chip-btn" style="justify-content: center; padding: 7px 8px; font-size: 0.82rem; white-space: nowrap;" onclick="selectChip('condicaoTempo', 'chuva leve', this, 'chip-blue')">
                                                                🌧️ Chuva Leve
                                                            </button>
                                                            <button type="button" id="chip-tempo-chuva-densa" class="chip-btn" style="justify-content: center; padding: 7px 8px; font-size: 0.82rem; white-space: nowrap;" onclick="selectChip('condicaoTempo', 'chuva densa', this, 'chip-blue')">
                                                                ⛈️ Chuva Densa
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- 4. STATUS DO VEÍCULO DEFINIDO PELO GERENTE (SOMENTE INFORMATIVO) -->
                                                <div id="box-veiculo-status-pesquisador" style="display: none; margin-top: 14px; padding: 11px 14px; background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 0.85rem; color: #475569;">
                                                </div>

                                            </div><!-- Fim do #bloco-campos-pesquisador -->

                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- BOTÃO PRINCIPAL DE INICIAR CONTAGEM (PESQUISADOR) -->
                            <div style="margin-top: 20px; display: flex; flex-direction: column; gap: 10px;">
                                <button type="submit" id="btn-iniciar-contagem" class="btn-iniciar-contagem-verde is-pendente" onclick="return tentarEntrarPainelContagem(event);">
                                    <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M8 5.14v13.72a1 1 0 0 0 1.5.86l11-6.86a1 1 0 0 0 0-1.72l-11-6.86a1 1 0 0 0-1.5.86z"/>
                                    </svg>
                                    <span>Iniciar Contagem</span>
                                </button>
                                <button type="button" id="btn-obs-geral-inicio" onclick="abrirModalObservacaoGeral()" style="width: 100%; padding: 11px 16px; border-radius: 12px; border: 1.5px solid #cbd5e1; background: #f8fafc; color: #1e293b; font-weight: 700; font-size: 0.88rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; transition: all 0.2s;">
                                    <span>📝 Observação Geral (Ônibus Não Lançado)</span>
                                </button>
                            </div>
                        </form>
                        <?php if ($isAdmin): ?>
                        </div>
                        <?php endif; ?>

                        <?php endif; ?>

                    <?php else: ?>

                        <!-- DASHBOARD OPERACIONAL DO CONTADOR (SESSÃO ATIVA) -->
                        <div class="counter-wrapper">

                            <div class="session-card">
                                <div class="session-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                                    <div class="session-title">
                                        <span class="status-dot-small dot-green"></span>
                                        Sessão em Andamento
                                    </div>

                                    <div class="session-header-actions" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                                        <button type="button" onclick="abrirModalObservacaoGeral()" style="background: #fefce8; color: #a16207; border: 1px solid #fde047; padding: 8px 14px; border-radius: 8px; font-weight: 700; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; gap: 6px; transition: all 0.2s;">
                                            📝 Observação Geral
                                        </button>
                                        <!-- Botão Finalizar Contagem / Sair da Sessão -->
                                        <?php 
$ehCriadorOuAdm = ($isAdmin || (!empty($sessaoAtiva['idGerente']) && (int)$sessaoAtiva['idGerente'] === $usuarioId));
?>
    <form method="POST" action="index.php" onsubmit="return confirm('Deseja realmente encerrar sua pesquisa?');">
        <input type="hidden" name="action" value="sair_sessao_contagem">
        <input type="hidden" name="idPesquisa" value="<?php echo $sessaoAtiva['idPesquisa'] ?? $sessaoAtiva['idContagem']; ?>">
        <button type="submit" style="background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; padding: 8px 14px; border-radius: 8px; font-weight: 600; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; gap: 6px; transition: all 0.2s;" onmouseover="this.style.background='#dbeafe';" onmouseout="this.style.background='#eff6ff';">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
            </svg>
            Encerrar Minha Pesquisa
        </button>
    </form>
<?php if ($ehCriadorOuAdm): ?>
    <form method="POST" action="index.php" onsubmit="return confirm('Deseja realmente ENCERRAR esta pesquisa para todos os usuários?');">
        <input type="hidden" name="action" value="finalizar_pesquisa_gerente">
        <input type="hidden" name="idPesquisa" value="<?php echo $sessaoAtiva['idPesquisa'] ?? $sessaoAtiva['idContagem']; ?>">
        <button type="submit" style="background: #fff1f2; color: #e11d48; border: 1px solid #fecdd3; padding: 8px 14px; border-radius: 8px; font-weight: 600; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; gap: 6px; transition: all 0.2s;" onmouseover="this.style.background='#ffe4e6';" onmouseout="this.style.background='#fff1f2';">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 7.5A2.25 2.25 0 0 1 7.5 5.25h9a2.25 2.25 0 0 1 2.25 2.25v9a2.25 2.25 0 0 1-2.25 2.25h-9a2.25 2.25 0 0 1-2.25-2.25v-9Z" />
            </svg>
            Finalizar Pesquisa
        </button>
    </form>
<?php endif; ?>
                                    </div>

                                    <!-- Barra Compacta da Sessão no Mobile (Detalhes Colapsáveis + Menu de Ações) -->
                                    <div class="cb-mobile-session-bar cb-mobile-only">
                                        <button type="button" class="cb-session-toggle-info-btn" id="cb-btn-toggle-session-info" onclick="toggleMobileSessionInfo()">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="12" cy="12" r="10"></circle>
                                                <line x1="12" y1="16" x2="12" y2="12"></line>
                                                <line x1="12" y1="8" x2="12.01" y2="8"></line>
                                            </svg>
                                            <span id="cb-session-info-btn-text">Info da Linha ▾</span>
                                        </button>

                                        <div style="position: relative;">
                                            <button type="button" class="cb-session-actions-trigger" onclick="toggleMobileSessionMenu(event)">
                                                <span>⚙️ Ações</span>
                                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                                    <polyline points="6 9 12 15 18 9"></polyline>
                                                </svg>
                                            </button>

                                            <div class="cb-session-actions-dropdown" id="cb-mobile-session-dropdown">
                                                <button type="button" class="cb-session-action-item" onclick="closeMobileSessionMenu(); openAlterarLinhaVeiculoModal();">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                                                    </svg>
                                                    <span>Editar Linha / Veículo / Turno</span>
                                                </button>

                                                <form method="POST" action="index.php" onsubmit="return confirm('Deseja realmente encerrar sua pesquisa?');">
                                                    <input type="hidden" name="action" value="sair_sessao_contagem">
                                                    <input type="hidden" name="idPesquisa" value="<?php echo $sessaoAtiva['idPesquisa'] ?? $sessaoAtiva['idContagem']; ?>">
                                                    <button type="submit" class="cb-session-action-item cb-action-danger">
                                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
                                                        </svg>
                                                        <span>Encerrar Minha Pesquisa</span>
                                                    </button>
                                                </form>
                                                <?php if ($ehCriadorOuAdm): ?>
                                                <form method="POST" action="index.php" onsubmit="return confirm('Deseja realmente ENCERRAR esta pesquisa para todos os usuários?');">
                                                    <input type="hidden" name="action" value="finalizar_pesquisa_gerente">
                                                    <input type="hidden" name="idPesquisa" value="<?php echo $sessaoAtiva['idPesquisa'] ?? $sessaoAtiva['idContagem']; ?>">
                                                    <button type="submit" class="cb-session-action-item cb-action-danger">
                                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 7.5A2.25 2.25 0 0 1 7.5 5.25h9a2.25 2.25 0 0 1 2.25 2.25v9a2.25 2.25 0 0 1-2.25 2.25h-9a2.25 2.25 0 0 1-2.25-2.25v-9Z" />
                                                        </svg>
                                                        <span>Finalizar Pesquisa</span>
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="session-info-grid cb-mobile-collapsed" id="cb-session-info-grid">
                                    <div class="session-info-item session-info-clickable" onclick="openAlterarLinhaVeiculoModal()" title="Clique para editar Linha, Veículo ou Turno">
                                        <div style="display: flex; justify-content: space-between; align-items: center;">
                                            <label style="margin:0; cursor: pointer;">Linha</label>
                                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: #2563eb;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                        </div>
                                        <span id="session-linha-text" style="font-weight: 700; color: #1e3a8a;">
                                            <?php echo htmlspecialchars(!empty($sessaoAtiva['linhaNumero']) ? $sessaoAtiva['linhaNumero'] : 'Linha #'.$sessaoAtiva['idLinha']); ?>
                                        </span>
                                    </div>

                                    <div class="session-info-item session-info-clickable" onclick="openAlterarLinhaVeiculoModal()" title="Clique para editar Veículo ou Turno">
                                        <div style="display: flex; justify-content: space-between; align-items: center;">
                                            <label style="margin:0; cursor: pointer;">Turno</label>
                                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: #2563eb;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                        </div>
                                        <span id="session-turno-text" style="font-weight: 700; color: #000000;">
                                            <?php 
                                                $tAtiv = !empty($sessaoAtiva['turno']) ? $sessaoAtiva['turno'] : 'Matutino';
                                                echo htmlspecialchars($tAtiv); 
                                            ?>
                                        </span>
                                    </div>

                                    <div class="session-info-item">
                                        <label>Local de Parada</label>
                                        <span>
                                            <?php echo htmlspecialchars($sessaoAtiva['nomeLocal'] ? $sessaoAtiva['nomeLocal'] : 'Local'); ?>
                                        </span>
                                    </div>

                                    <div class="session-info-item">
                                        <label>Sentido (Viagem)</label>
                                        <span>
                                            <strong style="color: #0054A6; font-weight: 700;">
                                                <?php 
                                                    $sAtual = !empty($sessaoAtiva['sentido']) ? $sessaoAtiva['sentido'] : '';
                                                    if (strtolower($sAtual) === 'volta') {
                                                        echo '⬅️ Volta';
                                                    } elseif (strtolower($sAtual) === 'ida') {
                                                        echo '➡️ Ida';
                                                    } else {
                                                        echo '<span style="color: #64748b; font-weight: 500;">Não informado</span>';
                                                    }
                                                ?>
                                            </strong>
                                        </span>
                                    </div>

                                    <div class="session-info-item session-info-clickable" onclick="openAlterarLinhaVeiculoModal()" title="Clique para editar Condição do Tempo">
                                        <div style="display: flex; justify-content: space-between; align-items: center;">
                                            <label style="margin:0; cursor: pointer;">Tempo</label>
                                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="color: #2563eb;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                        </div>
                                        <span id="session-tempo-text" style="font-weight: 700; color: #0f172a;">
                                            <?php echo htmlspecialchars(!empty($sessaoAtiva['condTempo']) ? $sessaoAtiva['condTempo'] : 'Bom'); ?>
                                        </span>
                                    </div>

                                    <div class="session-info-item">
                                        <label>Modo de Contagem</label>
                                        <span>
                                            <strong style="color: <?php echo (isset($sessaoAtiva['tipoContagem']) && stripos($sessaoAtiva['tipoContagem'], 'perc') !== false) ? '#7e22ce' : '#0054A6'; ?>;">
                                                <?php echo (isset($sessaoAtiva['tipoContagem']) && stripos($sessaoAtiva['tipoContagem'], 'perc') !== false) ? '% Percentual' : '👥 Quantidade'; ?>
                                            </strong>
                                        </span>
                                    </div>
                                </div>

                                <?php
                                    $tipoCont = isset($sessaoAtiva['tipoContagem']) ? strtolower(trim($sessaoAtiva['tipoContagem'])) : 'percentual';
                                ?>

                                <!-- DISPLAY DO CONTADOR (PERCENTUAL OU QUANTIDADE) -->
                                <?php if ($tipoCont === 'percentual' || stripos($tipoCont, 'perc') !== false): ?>
                                    <div class="counter-display-card" style="background: linear-gradient(135deg, #4c1d95 0%, #7e22ce 100%); padding: 24px; text-align: center; border-radius: 16px; margin-bottom: 20px;">
                                        <div class="counter-label" style="color: #e9d5ff; font-weight: 600; font-size: 0.95rem;">Nível de Ocupação (% Estimada)</div>
                                        <div class="counter-number" id="counterTotalPercent" style="color: #ffffff; font-size: 3.5rem; font-weight: 800; text-shadow: 0 4px 12px rgba(0,0,0,0.3); margin: 6px 0;"><?php echo $contagemInformadaSessao ? calcPercentualStr($sessaoAtiva['totalPassageiros']) : '%'; ?></div>
                                        <div style="color: #d8b4fe; font-size: 0.95rem; font-weight: 600;">
                                            Total acumulado: <span id="counterTotalNum" style="color: #ffffff; font-weight: 800;"><?php echo $contagemInformadaSessao ? (int)$sessaoAtiva['totalPassageiros'] : '—'; ?></span> passageiros
                                        </div>
                                    </div>

                                    <!-- BOTOEIRA DE DEFINIÇÃO EM PORCENTAGEM (SUBSTITUIÇÃO DE VALOR) -->
                                    <div class="percent-btn-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px; margin-bottom: 20px;">
                                        <?php 
                                            $totAtual = (int)$sessaoAtiva['totalPassageiros'];
                                            $opcoesPct = [
                                                ['pct' => '0%',   'qtd' => 0,   'label' => '(0 pas.)',    'bg' => '#f8fafc', 'border' => '#64748b', 'color' => '#334155'],
                                                ['pct' => '15%',  'qtd' => 13,  'label' => '(13 pas.)',   'bg' => '#eff6ff', 'border' => '#3b82f6', 'color' => '#1d4ed8'],
                                                ['pct' => '35%',  'qtd' => 30,  'label' => '(30 pas.)',   'bg' => '#eff6ff', 'border' => '#3b82f6', 'color' => '#1d4ed8'],
                                                ['pct' => '50%',  'qtd' => 42,  'label' => '(42 pas.)',   'bg' => '#f0fdf4', 'border' => '#22c55e', 'color' => '#15803d'],
                                                ['pct' => '65%',  'qtd' => 54,  'label' => '(54 pas.)',   'bg' => '#fefce8', 'border' => '#eab308', 'color' => '#854d0e'],
                                                ['pct' => '100%', 'qtd' => 82,  'label' => '(82 pas.)',   'bg' => '#faf5ff', 'border' => '#a855f7', 'color' => '#6b21a8'],
                                                ['pct' => '120%', 'qtd' => 100, 'label' => '(>100 pas.)', 'bg' => '#fff1f2', 'border' => '#f43f5e', 'color' => '#be123c'],
                                            ];
                                        ?>
                                        <?php foreach ($opcoesPct as $op): ?>
                                            <?php 
                                                $isAtivoPct = ($contagemInformadaSessao && $totAtual === $op['qtd']);
                                            ?>
                                            <button type="button" 
                                                    class="btn-count-percent <?php echo $isAtivoPct ? 'active-percent' : ''; ?>" 
                                                    data-qtd="<?php echo $op['qtd']; ?>"
                                                    onclick="sendIncrement(<?php echo $op['qtd']; ?>, 'substituir', this)" 
                                                    style="background: <?php echo $op['bg']; ?>; border: 2.5px solid <?php echo $op['border']; ?>; color: <?php echo $op['color']; ?>; border-radius: 14px; padding: 14px 10px; font-family: inherit; cursor: pointer; text-align: center; transition: all 0.2s; <?php echo $isAtivoPct ? 'box-shadow: 0 6px 16px rgba(0,0,0,0.15); transform: translateY(-2px) scale(1.03);' : ''; ?>">
                                                <div style="font-size: 1.4rem; font-weight: 800;"><?php echo $op['pct']; ?></div>
                                                <div style="font-size: 0.8rem; font-weight: 600; opacity: 0.85;"><?php echo $op['label']; ?></div>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>

                                <?php else: ?>

                                    <!-- BOTOEIRA NUMÉRICA PADRÃO -->
                                    <div class="counter-display-card">
                                        <div class="counter-label">Total de Passageiros Embarcados</div>
                                        <div class="counter-number" id="counterTotal"><?php echo $contagemInformadaSessao ? (int)$sessaoAtiva['totalPassageiros'] : '—'; ?></div>
                                    </div>

                                    <div class="counter-btn-grid" style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 20px;">
                                        <button type="button" class="btn-count btn-zero-count" onclick="zerarContagemQuantidade(this)" title="Zerar a contagem atual" style="background: linear-gradient(135deg, #64748b 0%, #475569 100%) !important; color: #ffffff !important; border: none !important; border-radius: 14px !important; padding: 14px 8px !important; font-family: inherit; cursor: pointer; text-align: center; transition: all 0.2s; box-shadow: 0 4px 12px rgba(71,85,105,0.25);">
                                            <span style="font-size: 1.5rem; font-weight: 800; display: block; line-height: 1;">0</span>
                                            <span class="btn-count-subtext" style="font-size: 0.78rem; font-weight: 700; opacity: 0.95;">Zerar</span>
                                        </button>

                                        <button type="button" class="btn-count btn-plus-1" onclick="sendIncrement(1)">
                                            <span>+1</span>
                                            <span class="btn-count-subtext">Passageiro</span>
                                        </button>

                                        <button type="button" class="btn-count btn-plus-5" onclick="sendIncrement(5)">
                                            <span>+5</span>
                                            <span class="btn-count-subtext">Grupo</span>
                                        </button>

                                        <button type="button" class="btn-count btn-plus-10" onclick="sendIncrement(10)">
                                            <span>+10</span>
                                            <span class="btn-count-subtext">Lote Rápido</span>
                                        </button>
                                    </div>
                                <?php endif; ?>

                                <!-- PARTE DOS VEÍCULOS SELECIONADOS (COLOCADA ACIMA DO BOTÃO SALVAR CONTAGEM) -->
                                <div class="secao-veiculos-painel" style="margin-top: 18px; margin-bottom: 18px;">
                                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; flex-wrap: wrap; gap: 8px;">
                                        <div style="display: flex; align-items: center; gap: 8px;">
                                            <label style="font-weight: 800; font-size: 0.94rem; color: #1e293b; margin: 0; display: flex; align-items: center; gap: 6px;">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="color: #2563eb;">
                                                    <rect x="3" y="6" width="18" height="13" rx="2"></rect>
                                                    <path d="M7 6V4a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v2"></path>
                                                    <circle cx="7" cy="15" r="1"></circle>
                                                    <circle cx="17" cy="15" r="1"></circle>
                                                </svg>
                                                Veículos
                                            </label>
                                            <span id="badge-total-onibus-cadastrados" style="font-size: 0.78rem; font-weight: 700; color: <?php echo (count($veiculosSessao) > 0) ? '#2563eb' : '#64748b'; ?>; background: <?php echo (count($veiculosSessao) > 0) ? '#eff6ff' : '#f1f5f9'; ?>; padding: 2px 8px; border-radius: 9999px; border: 1px solid <?php echo (count($veiculosSessao) > 0) ? '#bfdbfe' : '#cbd5e1'; ?>;">
                                                <?php echo (count($veiculosSessao) > 0) ? (count($veiculosSessao) . ' registrado(s)') : 'Não informado'; ?>
                                            </span>
                                        </div>
                                    </div>

                                    <!-- Browser de pesquisa rápida de veículos por prefixo -->
                                    <div class="browser-veiculos-painel" style="margin-bottom: 12px; position: relative; width: 100%;">
                                        <div style="position: relative; width: 100%;">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #94a3b8; pointer-events: none;">
                                                <circle cx="11" cy="11" r="8"></circle>
                                                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                                            </svg>
                                            <input type="text" 
                                                   id="input-busca-onibus-painel" 
                                                   placeholder="Digite os números do prefixo..." 
                                                   autocomplete="off"
                                                   style="width: 100%; padding: 11px 16px 11px 40px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.92rem; outline: none; box-sizing: border-box; transition: all 0.2s;"
                                            >
                                            <!-- Dropdown com sugestões ordenadas por prefixos mais próximos em tempo real -->
                                            <div id="dropdown-sugestoes-onibus-painel" style="display: none; position: absolute; left: 0; right: 0; top: calc(100% + 4px); background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 10px; max-height: 220px; overflow-y: auto; z-index: 1000; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.15);">
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Grade de cards com os ônibus registrados para ser escolhidos -->
                                    <div id="grid-onibus-registrados" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; max-height: 240px; overflow-y: auto; padding: 6px; background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px;">
                                        <?php 
                                            $qtdVeiculosSessao = count($veiculosSessao);
                                            $idVeicAtivoInicial = !empty($sessaoAtiva['idVeiculo']) ? (int)$sessaoAtiva['idVeiculo'] : 0;
                                        ?>
                                        <?php if ($qtdVeiculosSessao > 0): ?>
                                            <?php foreach ($veiculosSessao as $v): ?>
                                                <?php 
                                                    $isVeicAtivo = ($idVeicAtivoInicial > 0 && (int)$v['idVeiculo'] === $idVeicAtivoInicial);
                                                    $numFmt = htmlspecialchars(formatarNumeroVeiculo($v['prefixo']));
                                                    $pref = htmlspecialchars($v['prefixo']);
                                                    $plc = !empty($v['placa']) ? htmlspecialchars($v['placa']) : '';
                                                    $searchData = strtolower($v['prefixo'] . ' ' . $numFmt . ' ' . $plc);
                                                ?>
                                                <button type="button" 
                                                        class="btn-opcao-onibus <?php echo $isVeicAtivo ? 'onibus-ativo' : ''; ?>" 
                                                        id="btn-veiculo-opt-<?php echo $v['idVeiculo']; ?>" 
                                                        data-id-veiculo="<?php echo $v['idVeiculo']; ?>" 
                                                        data-prefixo="<?php echo $pref; ?>" 
                                                        data-placa="<?php echo $plc; ?>" 
                                                        data-search="<?php echo $searchData; ?>" 
                                                        onclick="selecionarOnibusContagem(<?php echo $v['idVeiculo']; ?>, '<?php echo addslashes($pref); ?>')"
                                                        style="display: flex; flex-direction: column; align-items: flex-start; padding: 10px 12px; border-radius: 10px; border: 2px solid <?php echo $isVeicAtivo ? '#2563eb' : '#cbd5e1'; ?>; background: <?php echo $isVeicAtivo ? '#eff6ff' : '#ffffff'; ?>; cursor: pointer; text-align: left; transition: all 0.2s; position: relative;">
                                                    <div style="display: flex; align-items: center; justify-content: space-between; width: 100%; margin-bottom: 3px;">
                                                        <span style="font-weight: 800; font-size: 0.95rem; color: <?php echo $isVeicAtivo ? '#1d4ed8' : '#0f172a'; ?>;">
                                                            🚌 <?php echo $numFmt; ?>
                                                        </span>
                                                        <div style="display: flex; align-items: center; gap: 4px;">
                                                            <span class="badge-onibus-status" style="font-size: 0.68rem; font-weight: 800; color: #16a34a; background: #dcfce7; padding: 2px 6px; border-radius: 4px; display: <?php echo $isVeicAtivo ? 'inline-block' : 'none'; ?>;">
                                                                ✓ ATIVO
                                                            </span>
                                                            <span onclick="removerOnibusDiretoContagem(<?php echo (int)$v['idVeiculo']; ?>, event)" title="Remover da contagem" style="font-size: 1.15rem; line-height: 1; color: #94a3b8; padding: 0 4px; border-radius: 4px; cursor: pointer; transition: color 0.15s;" onmouseover="this.style.color='#dc2626'" onmouseout="this.style.color='#94a3b8'">&times;</span>
                                                        </div>
                                                    </div>
                                                    <?php if ($plc): ?>
                                                        <div style="font-size: 0.75rem; color: #64748b; font-weight: 600;">
                                                            Placa: <?php echo $plc; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </button>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div id="msg-sem-veiculos-painel" style="grid-column: 1 / -1; padding: 16px; text-align: center; color: #64748b; font-size: 0.85rem; background: #ffffff; border-radius: 8px; border: 1px dashed #cbd5e1;">
                                                Veículo: <strong>Não informado</strong> pelo gerente. Digite os números do prefixo acima caso queira informar um veículo.
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- BOTÃO SALVAR CONTAGEM (LOGO ABAIXO DOS VEÍCULOS) -->
                                <div style="margin-bottom: 20px;">
                                    <button type="button" class="btn-count btn-save-action" onclick="salvarContagemAtiva()" id="btn-salvar-contagem" style="width: 100%; background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%); color: #ffffff; border: none; padding: 16px; border-radius: 14px; font-weight: 800; font-size: 1.1rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; box-shadow: 0 4px 14px rgba(37,99,235,0.3); transition: all 0.2s;">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" width="22" height="22">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M17.593 3.322c.11.128.19.278.234.442l.7 2.622A2.25 2.25 0 0 1 16.34 9H7.66a2.25 2.25 0 0 1-2.187-2.616l.7-2.622a2.25 2.25 0 0 1 .476-.884l1.5-1.5A2.25 2.25 0 0 1 9.75 1h4.5c.597 0 1.17.238 1.591.659l1.752 1.663zM12 12a3 3 0 1 0 0 6 3 3 0 0 0 0-6z" />
                                        </svg>
                                        <span>Salvar Contagem</span>
                                    </button>
                                </div>
                            </div>

                            <!-- HISTÓRICO DE LANÇAMENTOS E AUDITORIA DA SESSÃO ATIVA -->
                            <div class="session-card">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                                    <h3 style="font-size: 1.1rem; font-weight: 700; color: #1e293b; margin: 0; display: flex; align-items: center; gap: 8px;">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="20" height="20" style="color: #0054A6;">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                        </svg>
                                        Registros Recentes desta Sessão
                                    </h3>

                                    <button type="button" onclick="openExpandLogsModal()" class="btn-expand-logs" style="background: #f1f5f9; color: #0054A6; border: 1px solid #cbd5e1; padding: 7px 14px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: flex; align-items: center; gap: 6px; transition: all 0.2s; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" width="16" height="16">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15" />
                                        </svg>
                                        <span>Expandir Tabela (Tela Cheia)</span>
                                    </button>
                                </div>

                                <div style="overflow-x: auto;">
                                    <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 0.9rem;">
                                        <thead>
                                            <tr style="border-bottom: 2px solid #e2e8f0; color: #64748b; font-size: 0.78rem; text-transform: uppercase;">
                                                <th style="padding: 10px 12px;">Horário</th>
                                                <th style="padding: 10px 12px;">Veículo</th>
                                                <th style="padding: 10px 12px;">Quantidade</th>
                                                <th style="padding: 10px 12px;">Observação / Justificativa</th>
                                                <th style="padding: 10px 12px; text-align: center; width: 140px;">Observação</th>
                                            </tr>
                                        </thead>
                                        <tbody id="logsTableBody">
                                            <?php if (count($registrosSessao) === 0): ?>
                                                <tr>
                                                    <td colspan="5" style="padding: 24px; text-align: center; color: #94a3b8;">
                                                        Nenhum registro efetuado ainda nesta sessão. Use os botões acima para iniciar a contagem.
                                                    </td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($registrosSessao as $reg): 
                                                    $temObsSess = !empty($reg['observacao']);
                                                    $obsSessTxt = $temObsSess ? (string)$reg['observacao'] : '';
                                                    $regIdCont = (int)$reg['idContagem'];
                                                    $regHora = $reg['horaFormatada'];
                                                    $regVeic = !empty($reg['veiculoPrefixo']) ? formatarNumeroVeiculo($reg['veiculoPrefixo']) : (!empty($reg['veiculoPlaca']) ? $reg['veiculoPlaca'] : 'S/ Veículo');
                                                ?>
                                                    <tr style="border-bottom: 1px solid #f1f5f9;" id="row-log-sessao-<?php echo $regIdCont; ?>">
                                                        <td style="padding: 12px; font-weight: 600; color: #475569;">
                                                            <?php echo htmlspecialchars($reg['horaFormatada']); ?>
                                                        </td>
                                                        <td style="padding: 12px;">
                                                            <?php if (!empty($reg['veiculoPrefixo'])): ?>
                                                                <span style="display: inline-flex; align-items: center; gap: 5px; background: #eff6ff; color: #1e40af; border: 1px solid #dbeafe; padding: 3px 8px; border-radius: 6px; font-size: 0.84rem; font-weight: 700;">
                                                                    🚌 <?php echo htmlspecialchars(formatarNumeroVeiculo($reg['veiculoPrefixo'])); ?>
                                                                </span>
                                                            <?php elseif (!empty($reg['veiculoPlaca'])): ?>
                                                                <span style="display: inline-flex; align-items: center; gap: 5px; background: #f8fafc; color: #475569; border: 1px solid #cbd5e1; padding: 3px 8px; border-radius: 6px; font-size: 0.82rem; font-weight: 600;">
                                                                    <?php echo htmlspecialchars($reg['veiculoPlaca']); ?>
                                                                </span>
                                                            <?php else: ?>
                                                                <span style="color: #94a3b8; font-size: 0.82rem;">Não informado</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td style="padding: 12px; font-weight: 800; font-size: 1.05rem; color: <?php echo (float)$reg['quantidade'] >= 0 ? '#2563eb' : '#dc2626'; ?>;">
                                                            <?php 
                                                                if ((float)$reg['quantidade'] >= 0) {
                                                                    echo (isset($tipoCont) && stripos($tipoCont, 'perc') !== false) 
                                                                        ? calcPercentualStr($reg['quantidade'], $reg['veiculoCapacidade'] ?? null) . ' (' . (int)$reg['quantidade'] . ' pas.)' 
                                                                        : (int)$reg['quantidade'] . ' pas.';
                                                                } else {
                                                                    echo (int)$reg['quantidade'];
                                                                }
                                                            ?>
                                                        </td>
                                                        <td style="padding: 12px; color: #334155;">
                                                            <?php 
                                                                if ((float)$reg['quantidade'] >= 0 || (!empty($reg['justificativa']) && strpos($reg['justificativa'], 'Operação Salva.') === 0)) {
                                                                    echo '<span style="color: #15803d; font-weight: 600;">✓ Contagem salva</span>';
                                                                } elseif (!empty($reg['justificativa'])) {
                                                                    echo htmlspecialchars($reg['justificativa']);
                                                                } else {
                                                                    echo '<em style="color:#a1a1aa;">Contagem direta</em>';
                                                                }
                                                            ?>
                                                        </td>
                                                        <td style="padding: 12px; text-align: center;">
                                                            <?php
                                                                $obsStatusSess = strtolower(trim((string)($reg['obs_status'] ?? '')));
                                                                $obsColorSess = ($obsStatusSess === 'aceita') ? '#22c55e' : '#ef4444';
                                                                $obsTitleSess = ($obsStatusSess === 'aceita') ? 'Observação aceita' : (($obsStatusSess === 'rejeitada') ? 'Observação recusada' : 'Observação aguardando decisão');
                                                            ?>
                                                            <div style="display: inline-flex; align-items: center; gap: 6px; justify-content: center;">
                                                                <button type="button" 
                                                                        class="btn-obs-sessao <?php echo $temObsSess ? 'has-obs' : ''; ?>"
                                                                        onclick="abrirModalObservacaoSessao(this)"
                                                                        data-id="<?php echo $regIdCont; ?>"
                                                                        data-obs="<?php echo htmlspecialchars($obsSessTxt, ENT_QUOTES, 'UTF-8'); ?>"
                                                                        data-hora="<?php echo htmlspecialchars($regHora, ENT_QUOTES, 'UTF-8'); ?>"
                                                                        data-veiculo="<?php echo htmlspecialchars($regVeic, ENT_QUOTES, 'UTF-8'); ?>" data-tipo-transporte="<?php echo htmlspecialchars($sessaoAtiva['tipoTransporte'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" data-tipo-contagem="<?php echo htmlspecialchars($sessaoAtiva['tipoContagem'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                                                        title="<?php echo $temObsSess ? htmlspecialchars('Observação: ' . $obsSessTxt) : 'Adicionar observação a este registro'; ?>"
                                                                        style="background: <?php echo $temObsSess ? '#eff6ff' : '#f8fafc'; ?>; color: <?php echo $temObsSess ? '#1d4ed8' : '#475569'; ?>; border: 1.5px solid <?php echo $temObsSess ? '#93c5fd' : '#cbd5e1'; ?>; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: all 0.2s; box-shadow: 0 1px 2px rgba(0,0,0,0.04);">
                                                                    <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                                        <path d="M12 20h9"></path>
                                                                        <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"></path>
                                                                    </svg>
                                                                    <span><?php echo $temObsSess ? 'Obs Salva ✎' : 'Observação'; ?></span>
                                                                </button>
                                                                <?php if ($temObsSess): ?>
                                                                    <span class="obs-status-sinalizador" title="<?php echo htmlspecialchars($obsTitleSess, ENT_QUOTES, 'UTF-8'); ?>" style="width: 12px; height: 12px; border-radius: 50%; background: <?php echo $obsColorSess; ?>; display: inline-block; flex-shrink: 0; border: 2px solid #ffffff; box-shadow: 0 0 0 1px <?php echo $obsColorSess; ?>;"></span>
                                                                <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                        </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- ABA 2: MEU HISTÓRICO COMPLETO DE CONTAGENS (NOVO DESIGN) -->
                <div id="user-tab-historico" class="user-tab-content" style="display: <?php echo $isDashActiveTab ? 'block' : 'none'; ?>;">
                    <?php
                        if ($isSupervisor && !$isAdmin) {
                            $supPendReg = 0;
                            $supPendGer = 0;
                            try {
                                $stSupR = $pdo->prepare("
                                    SELECT COUNT(*)
                                    FROM cb_contagem ct
                                    JOIN cb_pesquisa_pesquisador pp ON ct.idPesquisaPesquisador = pp.idPesquisaPesquisador
                                    JOIN cb_pesquisa_supervisores ps ON pp.idPesquisa = ps.idPesquisa
                                    WHERE ps.idUsuario = ?
                                      AND (ct.obs_status = 'pendente' OR (ct.observacao IS NOT NULL AND ct.observacao != '' AND COALESCE(ct.observacao_resolvida, 0) = 0))
                                ");
                                $stSupR->execute([$usuarioId]);
                                $supPendReg = (int)$stSupR->fetchColumn();

                                $stSupG = $pdo->prepare("
                                    SELECT COUNT(*)
                                    FROM cb_observacoes_gerais og
                                    JOIN cb_pesquisa_supervisores ps ON og.idPesquisa = ps.idPesquisa
                                    WHERE ps.idUsuario = ? AND og.status = 'pendente'
                                ");
                                $stSupG->execute([$usuarioId]);
                                $supPendGer = (int)$stSupG->fetchColumn();
                            } catch (\Exception $exSupNotif) {}
                            $supPendTotal = $supPendReg + $supPendGer;
                            if ($supPendTotal > 0):
                    ?>
                    <div id="supervisor-notif-banner" style="margin-bottom: 16px; background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%); border: 1.5px solid #fcd34d; border-left: 6px solid #d97706; border-radius: 12px; padding: 14px 18px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; box-shadow: 0 4px 12px rgba(217,119,6,0.1);">
                        <div style="display: flex; align-items: center; gap: 12px;">
                            <span style="font-size: 1.4rem;">🔔</span>
                            <div>
                                <div style="font-weight: 800; font-size: 0.95rem; color: #92400e;">
                                    Você tem <?php echo $supPendTotal; ?> observação(ões) aguardando sua decisão
                                </div>
                                <div style="font-size: 0.82rem; color: #b45309;">
                                    <?php if ($supPendReg > 0) echo "<strong>{$supPendReg}</strong> em registros de contagem"; ?>
                                    <?php if ($supPendReg > 0 && $supPendGer > 0) echo " • "; ?>
                                    <?php if ($supPendGer > 0) echo "<strong>{$supPendGer}</strong> observação(ões) geral(is)"; ?>
                                </div>
                            </div>
                        </div>
                        <a href="#dash-table-container-1" onclick="const el = document.querySelector('.badge-dot-obs'); if (el) el.scrollIntoView({behavior:'smooth', block:'center'});" style="background: #d97706; color: #ffffff; padding: 8px 14px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; text-decoration: none;">
                            Ver pendências ↓
                        </a>
                    </div>
                    <?php endif; } ?>
                    
                    <!-- 1. CARTÃO DE FILTROS DA PESQUISA (LAYOUT FIDELIDADE IMAGEM) -->
                    <div id="card-filtros-topo" class="panel-card" style="<?php echo ($visaoAtiva === 'graficos') ? 'display: none;' : ''; ?> margin-bottom: 20px; border-radius: 12px; background: #ffffff; border: 1px solid #e2e8f0; box-shadow: 0 2px 8px rgba(0,0,0,0.02);">
                        <div class="panel-card-body" style="padding: 16px 20px;">
                            <!-- Botão Mobile para Expandir/Recolher Filtros da Pesquisa -->
                            <button type="button" class="cb-mobile-filter-toggle cb-mobile-only" onclick="toggleMobileDashFilters()">
                                <span class="cb-filter-left">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                        <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"></polygon>
                                    </svg>
                                    <span>Filtros da Pesquisa</span>
                                </span>
                                <span class="cb-filter-badge" id="cb-mobile-filter-toggle-label">Mostrar Filtros ▾</span>
                            </button>

                            <form method="GET" action="index.php" id="form-filtros-historico" class="cb-mobile-collapsed">
                                <input type="hidden" name="tab" value="historico">
                                <input type="hidden" name="visao" id="dash_input_visao" value="<?php echo htmlspecialchars($visaoAtiva); ?>">
                                
                                <div class="dash-filters-grid" style="display: flex; flex-wrap: wrap; align-items: flex-end; gap: 14px;">
                                    
                                    <!-- GROUP 1: PERÍODO -->
                                    <div class="dash-filter-col-periodo" style="display: flex; flex-direction: column; gap: 4px;">
                                        <span style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a;">Período</span>
                                        <div class="dash-filter-pair-inputs" style="display: flex; gap: 8px; align-items: center;">
                                            
                                            <!-- Data início -->
                                            <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 10px; background: #ffffff; min-width: 140px; display: flex; flex-direction: column; cursor: pointer; transition: all 0.2s ease;">
                                                <label style="font-size: 0.7rem; color: #475569; font-weight: 700; line-height: 1; pointer-events: none; cursor: pointer; user-select: none;">Data de início</label>
                                                <input type="date" name="data_inicio" value="<?php echo htmlspecialchars($filtroDataInicio); ?>" <?php echo $pesqPeriodoMin !== '' ? 'min="' . htmlspecialchars($pesqPeriodoMin) . '"' : ''; ?> <?php echo $pesqPeriodoMax !== '' ? 'max="' . htmlspecialchars($pesqPeriodoMax) . '"' : ''; ?> onchange="this.form.submit()" onclick="if(typeof this.showPicker==='function'){try{this.showPicker();}catch(e){}}" style="border: none; outline: none; background: transparent; font-size: 0.84rem; font-weight: 700; color: #1e293b; width: 100%; margin-top: 2px; cursor: pointer;">
                                            </div>

                                            <!-- Data fim -->
                                            <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 10px; background: #ffffff; min-width: 140px; display: flex; flex-direction: column; cursor: pointer; transition: all 0.2s ease;">
                                                <label style="font-size: 0.7rem; color: #475569; font-weight: 700; line-height: 1; pointer-events: none; cursor: pointer; user-select: none;">Data de fim</label>
                                                <input type="date" name="data_fim" value="<?php echo htmlspecialchars($filtroDataFim); ?>" <?php echo $pesqPeriodoMin !== '' ? 'min="' . htmlspecialchars($pesqPeriodoMin) . '"' : ''; ?> <?php echo $pesqPeriodoMax !== '' ? 'max="' . htmlspecialchars($pesqPeriodoMax) . '"' : ''; ?> onchange="this.form.submit()" onclick="if(typeof this.showPicker==='function'){try{this.showPicker();}catch(e){}}" style="border: none; outline: none; background: transparent; font-size: 0.84rem; font-weight: 700; color: #1e293b; width: 100%; margin-top: 2px; cursor: pointer;">
                                            </div>

                                        </div>
                                    </div>

                                    <!-- GROUP 2: HORÁRIO -->
                                    <div class="dash-filter-col-horario" style="display: flex; flex-direction: column; gap: 4px;">
                                        <span style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a;">Horário</span>
                                        <div class="dash-filter-pair-inputs" style="display: flex; gap: 8px; align-items: center;">
                                            
                                            <!-- Hora início -->
                                            <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 10px; background: #ffffff; width: 110px; display: flex; flex-direction: column; cursor: pointer; transition: all 0.2s ease;">
                                                <label style="font-size: 0.7rem; color: #475569; font-weight: 700; line-height: 1; pointer-events: none; cursor: pointer; user-select: none;">Hora início</label>
                                                <input type="time" name="hora_inicio" value="<?php echo htmlspecialchars($filtroHoraInicio); ?>" step="60" onchange="this.form.submit()" onclick="if(typeof this.showPicker==='function'){try{this.showPicker();}catch(e){}}" style="border: none; outline: none; background: transparent; font-size: 0.84rem; font-weight: 700; color: #1e293b; width: 100%; margin-top: 2px; cursor: pointer;">
                                            </div>

                                            <!-- Hora fim -->
                                            <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 10px; background: #ffffff; width: 110px; display: flex; flex-direction: column; cursor: pointer; transition: all 0.2s ease;">
                                                <label style="font-size: 0.7rem; color: #475569; font-weight: 700; line-height: 1; pointer-events: none; cursor: pointer; user-select: none;">Hora fim</label>
                                                <input type="time" name="hora_fim" value="<?php echo htmlspecialchars($filtroHoraFim); ?>" step="60" onchange="this.form.submit()" onclick="if(typeof this.showPicker==='function'){try{this.showPicker();}catch(e){}}" style="border: none; outline: none; background: transparent; font-size: 0.84rem; font-weight: 700; color: #1e293b; width: 100%; margin-top: 2px; cursor: pointer;">
                                            </div>

                                        </div>
                                    </div>

                                    <!-- GROUP 3: PESQUISA -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 170px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Pesquisa</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="idPesquisa" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todas as Pesquisas</option>
                                                <?php foreach ($pesquisasFiltroDisponiveis as $pf): ?>
                                                    <option value="<?php echo (int)$pf['idPesquisa']; ?>" <?php echo ($filtroPesquisa == $pf['idPesquisa']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($pf['nome'] ?? ('Pesquisa #' . $pf['idPesquisa'])); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- GROUP 4: EMPRESA -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 140px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Empresa</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="idEmpresa" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todas</option>
                                                <?php foreach ($empresasDisponiveis as $emp): ?>
                                                    <option value="<?php echo $emp['idEmpresa']; ?>" <?php echo ($filtroEmpresa == $emp['idEmpresa']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($emp['nome']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- GROUP 4: LINHA -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 140px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Linha</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="idLinha" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todas</option>
                                                <?php foreach ($linhasDisponiveis as $l): ?>
                                                    <option value="<?php echo $l['idLinha']; ?>" <?php echo ($filtroLinha == $l['idLinha']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars(!empty($l['numero']) ? $l['numero'] . ' - ' . $l['descricao'] : 'Linha #' . $l['idLinha']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- GROUP 5: VEÍCULO -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 130px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Veículo</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="idVeiculo" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todos</option>
                                                <?php foreach ($veiculosDisponiveis as $v): ?>
                                                    <option value="<?php echo $v['idVeiculo']; ?>" <?php echo ($filtroVeiculo == $v['idVeiculo']) ? 'selected' : ''; ?>>
                                                        Prefixo <?php echo htmlspecialchars($v['prefixo']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- GROUP 6: LOCAL -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 140px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Local</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="idLocal" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todos</option>
                                                <?php foreach ($locaisDisponiveis as $loc): ?>
                                                    <option value="<?php echo $loc['idLocal']; ?>" <?php echo ($filtroLocal == $loc['idLocal']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($loc['local']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- GROUP 7: TIPO VIAGEM -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 130px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Tipo Viagem</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="tipoOperacao" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todos</option>
                                                <option value="embarque" <?php echo ($filtroTipoOp === 'embarque') ? 'selected' : ''; ?>>Embarque</option>
                                                <option value="desembarque" <?php echo ($filtroTipoOp === 'desembarque') ? 'selected' : ''; ?>>Desembarque</option>
                                                <option value="ida" <?php echo ($filtroTipoOp === 'ida') ? 'selected' : ''; ?>>Ida</option>
                                                <option value="volta" <?php echo ($filtroTipoOp === 'volta') ? 'selected' : ''; ?>>Volta</option>
                                            </select>
                                        </div>
                                    </div>

                                    <?php if ($canViewAllContagens && !$isVisualizador && !$isSupervisor): ?>
                                    <!-- GROUP 8: PESQUISADOR / USUÁRIO (GERENTE E ADMIN) -->
                                    <div style="display: flex; flex-direction: column; gap: 4px; min-width: 170px; flex: 1;">
                                        <span onclick="triggerInputPicker(this.nextElementSibling, event)" style="font-weight: 800; font-size: 0.82rem; color: #1e3a8a; cursor: pointer; user-select: none;">Pesquisador / Usuário</span>
                                        <div onclick="triggerInputPicker(this, event)" class="filter-box-clickable" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 10px; background: #ffffff; height: 42px; display: flex; align-items: center; cursor: pointer; position: relative; transition: all 0.2s ease;">
                                            <select name="idUsuario" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.86rem; font-weight: 600; color: #1e293b; width: 100%; height: 100%; cursor: pointer;">
                                                <option value="">Todos os Pesquisadores</option>
                                                <?php foreach ($usuariosPesquisadores as $usr): ?>
                                                    <option value="<?php echo $usr['idusuarios']; ?>" <?php echo ($filtroUsuario == $usr['idusuarios']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($usr['nome']) . ' (' . htmlspecialchars(!empty($usr['cargo']) ? $usr['cargo'] : 'Pesquisador') . ')'; ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <!-- ACTIONS BUTTONS -->
                                    <div class="dash-filter-actions-group" style="display: flex; gap: 8px; align-items: center;">
                                        <button type="submit" style="background: #2563eb; color: #ffffff; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; font-size: 0.86rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(37,99,235,0.25); height: 42px;">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="11" cy="11" r="8"></circle>
                                                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                                            </svg>
                                            <span>Filtrar</span>
                                        </button>

                                        <a href="index.php?tab=historico" style="background: #ffffff; color: #334155; border: 1px solid #cbd5e1; padding: 9px 14px; border-radius: 8px; font-weight: 600; font-size: 0.86rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; height: 42px; box-sizing: border-box;">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"></path>
                                            </svg>
                                            <span>Limpar</span>
                                        </a>
                                    </div>

                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- 2. QUADRO DE KPI METRIC CARDS (GRID DE 5 CARTÕES DE DESTAQUE) -->
                    <div id="card-kpis-topo" class="kpi-cards-grid" style="<?php echo ($visaoAtiva === 'graficos') ? 'display: none;' : 'display: grid;'; ?> grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 20px;">
                        
                        <!-- Card 1: Total de Viagens -->
                        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 16px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.02);">
                            <div style="color: #475569; font-weight: 700; font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
                                <span>🚍 Total de Viagens</span>
                            </div>
                            <div id="kpi-total-viagens" class="kpi-metric-val" style="color: #0f172a; font-size: 1.85rem; font-weight: 800; margin: 8px 0 2px; transition: all 0.25s ease;">
                                <?php echo $dashKpisMap['dash-t1']['viagens']; ?>
                            </div>
                            <div class="kpi-sub-label" style="color: #64748b; font-size: 0.78rem; font-weight: 600;">
                                <?php echo $dashKpisMap['dash-t1']['contextLabel']; ?>
                            </div>
                        </div>

                        <!-- Card 2: Passageiros Totais -->
                        <div style="background: #faf5ff; border: 1px solid #f3e8ff; border-radius: 16px; padding: 18px 20px;">
                            <div style="color: #7c3aed; font-weight: 700; font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
                                <span>👥 Passageiros Totais</span>
                            </div>
                            <div id="kpi-total-passageiros" class="kpi-metric-val" style="color: #6d28d9; font-size: 1.85rem; font-weight: 800; margin: 8px 0 2px; transition: all 0.25s ease;">
                                <?php echo $dashKpisMap['dash-t1']['passageiros']; ?>
                            </div>
                            <div class="kpi-sub-label" style="color: #5b21b6; font-size: 0.78rem; font-weight: 600; opacity: 0.85;">
                                <?php echo $dashKpisMap['dash-t1']['contextLabel']; ?>
                            </div>
                        </div>

                        <!-- Card 5: Média Ocupação (%) (exibido quando ativado) -->
                        <div id="card-kpi-media-pax" style="display: none; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 16px; padding: 18px 20px;">
                            <div style="color: #1d4ed8; font-weight: 700; font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
                                <span>🚌 Média Ocupação (%)</span>
                            </div>
                            <div id="kpi-media-pax-onibus" class="kpi-metric-val" style="color: #1e3a8a; font-size: 1.85rem; font-weight: 800; margin: 8px 0 2px; transition: all 0.25s ease;">
                                <?php echo $dashKpisMap['dash-t1']['mediaPax']; ?>
                            </div>
                            <div id="kpi-media-pax-sub" style="color: #1e40af; font-size: 0.78rem; font-weight: 600; opacity: 0.9;">
                                Média em <?php echo number_format($dashKpisMap['dash-t1']['qtdOnibus'], 0, ',', '.'); ?> ônibus
                            </div>
                        </div>

                    </div>

                    <!-- TABELA 1: GERAL -->
                    <div id="container-dash-t1" class="dash-table-card panel-card" style="<?php echo ($visaoAtiva === 'graficos') ? 'display: none;' : ''; ?> margin-bottom: 24px;">
                        <div class="panel-card-header" style="background: #ffffff; padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                            <div>
                                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                                    <span>📊 Geral — Auditoria Detalhada de Contagens</span>
                                </h3>
                                <p style="margin: 2px 0 0; font-size: 0.8rem; color: #64748b;">Detalhamento operacional por data, horário, empresa, local, linha e veículo com totais para repasse</p>
                            </div>
                            <div class="dash-export-actions-wrap" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap; max-width: 100%; box-sizing: border-box;">
                                <?php if ($isAdmin || $isGerente || $isSupervisor): ?>
                                <!-- BOTÃO CRIAR NOVO REGISTRO MANUAL (ADMIN, GERENTE E SUPERVISOR) -->
                                <button type="button" onclick="abrirModalCriarRegistroSuperior()" style="background: #059669; color: #ffffff; border: none; padding: 7px 14px; border-radius: 10px; font-weight: 700; font-size: 0.8rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(5,150,105,0.25); transition: all 0.15s ease; white-space: nowrap;" onmouseover="this.style.background='#047857'" onmouseout="this.style.background='#059669'" title="Criar registro manualmente em uma pesquisa">
                                    <span>➕ Novo Registro</span>
                                </button>
                                <?php endif; ?>
                                <?php if ($isAdmin || $isVisualizador || $isGerente): ?>
                                <!-- BOTÃO VER GRÁFICOS NO TOPO DA TABELA (ADMIN, COORDENADOR E VISUALIZADOR) -->
                                <button type="button" onclick="openChartContainer()" style="background: #2563eb; color: #ffffff; border: none; padding: 7px 14px; border-radius: 10px; font-weight: 700; font-size: 0.8rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(37,99,235,0.25); transition: all 0.15s ease; white-space: nowrap;" onmouseover="this.style.background='#1d4ed8'" onmouseout="this.style.background='#2563eb'" title="Visualizar os dados em formato de gráfico">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"></path><path d="M22 12A10 10 0 0 0 12 2v10z"></path></svg>
                                    <span>Ver Gráficos</span>
                                </button>
                                <?php endif; ?>
                                <!-- BOTÃO COMPACTO DE EXPORTAR RELATÓRIO GERAL (CONSOLIDADO) -->
                                <div class="export-dropdown-wrapper gerente-export-report-wrapper" style="position: relative; display: inline-block; max-width: 100%;">
                                    <button type="button" onclick="toggleExportMenu('export-menu-geral', event)" style="background: #0f172a; color: #ffffff; border: none; padding: 7px 12px; border-radius: 10px; font-weight: 700; font-size: 0.8rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(15,23,42,0.2); transition: all 0.15s ease; white-space: nowrap;" onmouseover="this.style.background='#1e293b'" onmouseout="this.style.background='#0f172a'" title="Exportar Relatório">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                                        <span class="cb-desktop-label">Exportar Relatório</span><span class="cb-mobile-label">Exportar</span>
                                        <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
                                    </button>
                                    <div id="export-menu-geral" class="export-menu-box" style="display: none; position: absolute; right: 0; top: 112%; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 10px; box-shadow: 0 10px 25px rgba(0,0,0,0.12); min-width: 220px; z-index: 100; padding: 6px 0;">
                                        <div style="padding: 6px 14px 4px; font-size: 0.72rem; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #f1f5f9; margin-bottom: 4px;">
                                            Relatório de Contagens
                                        </div>
                                        <a href="javascript:void(0)" onclick="exportTable('all', 'pdf', 'Relatorio_Contagens_contaBuzu')" style="display: flex; align-items: center; gap: 8px; padding: 9px 14px; font-size: 0.83rem; color: #be123c; font-weight: 700; text-decoration: none; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                            📄 Exportar para PDF
                                        </a>
                                        <a href="javascript:void(0)" onclick="exportTable('all', 'csv', 'Relatorio_Contagens_contaBuzu')" style="display: flex; align-items: center; gap: 8px; padding: 9px 14px; font-size: 0.83rem; color: #15803d; font-weight: 700; text-decoration: none; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                            📊 Exportar para CSV
                                        </a>
                                        <a href="javascript:void(0)" onclick="exportTable('all', 'doc', 'Relatorio_Contagens_contaBuzu')" style="display: flex; align-items: center; gap: 8px; padding: 9px 14px; font-size: 0.83rem; color: #1d4ed8; font-weight: 700; text-decoration: none; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                            📝 Exportar para DOC
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php if ($isAdmin || $isGerente || $isVisualizador || $isSupervisor): ?>
                        <div style="display: flex; gap: 10px; margin: 14px 16px 6px; align-items: center; flex-wrap: wrap;">
    <button type="button" id="btn-visao-normal" onclick="cbAlternarVisaoDashboard('normal')" style="padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer; border: 1.5px solid #2563eb; background: #2563eb; color: #ffffff; display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s ease;">
        📄 Visão Normal (Lançamentos)
    </button>
    <button type="button" id="btn-visao-pesquisas" onclick="cbAlternarVisaoDashboard('pesquisas')" style="padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer; border: 1.5px solid #cbd5e1; background: #ffffff; color: #475569; display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s ease;">
        📋 Visão por Pesquisa (Agrupada)
    </button>
</div>
                        <?php endif; ?>

<div id="wrap-tabela-normal">
<div class="dash-table-scroll-wrap" style="overflow-x: visible; padding: 10px 12px 16px;">
                            <table class="apps-table dash-fullfit-table" id="tbl-t1" style="width: 100%; table-layout: auto; border-collapse: collapse; font-size: 0.85rem;">
                                <thead>
                                    <tr style="border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.3px;">
                                        <th style="padding: 10px 7px; text-align: center; width: 65px;">ID</th>
                                        <th style="padding: 10px 8px; text-align: left;">Pesquisa</th>
                                        <th style="padding: 10px 7px; text-align: center;">Data</th>
                                        <th style="padding: 10px 7px; text-align: center;">Hora</th>
                                        <th style="padding: 10px 8px; text-align: left;">Empresa</th>
                                        <th style="padding: 10px 8px; text-align: left;">Local</th>
                                        <th style="padding: 10px 8px; text-align: left;">Linha</th>
                                        <th style="padding: 10px 7px; text-align: left;">Veículo</th>
                                        <th style="padding: 10px 7px; text-align: center;">Viagem</th>
                                        <th style="padding: 10px 7px; text-align: center;">Embarque/Desembarque</th>
                                        <th style="padding: 10px 7px; text-align: right; color: #1d4ed8;">Passageiros</th>
                                        <th class="col-metric-ocup-header" style="padding: 10px 7px; text-align: center;">Ocupação (%)</th>
                                        <?php if ($canViewAllContagens): ?>
                                            <th style="padding: 10px 8px; text-align: left;">Pesquisador</th>
                                        <?php endif; ?>
                                        <?php if ($isAdmin || $isGerente || $isSupervisor): ?>
                                            <th style="padding: 10px 8px; text-align: center; width: 85px;">Editar</th>
                                        <?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($dadosTabelaLinhaVeiculoDataHora)): ?>
                                        <tr><td colspan="<?php echo ($canViewAllContagens ? 13 : 12) + (($isAdmin || $isGerente || $isSupervisor) ? 1 : 0); ?>" style="text-align: center; padding: 30px; color: #94a3b8;">Nenhum registro localizado para os filtros selecionados.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($dadosTabelaLinhaVeiculoDataHora as $row): 
                                            $emb = (int)$row['embarques'];
                                            $des = (int)$row['desembarques'];
                                            $pax = max($emb, $des);
                                            if ($pax == 0 && !empty($row['ocupacaoInformada'])) $pax = (int)$row['ocupacaoInformada'];
                                            $ocup = cbCalcularOcupacao($row);
                                            $tipoOpT1 = !empty($row['tipoOperacao']) ? $row['tipoOperacao'] : (($des > 0 && $emb === 0) ? 'Desembarque' : 'Embarque');

                                            $obsText = !empty($row['observacaoContagem']) ? trim((string)$row['observacaoContagem']) : '';
                                            $obsResolvida = !empty($row['observacaoResolvida']);
                                            $temBolinhaVermelha = (!empty($obsText) && !$obsResolvida);
                                            $idContagemRow = !empty($row['idContagemReal']) ? (int)$row['idContagemReal'] : 0;
                                            $idPesquisaRow = (int)$row['idPesquisa'];
                                            $idVPRow = !empty($row['idVeiculoPesquisado']) ? (int)$row['idVeiculoPesquisado'] : 0;
                                            $idVeicRow = !empty($row['idVeiculoAtual']) ? (int)$row['idVeiculoAtual'] : 0;
                                            $dataHoraRow = htmlspecialchars($row['dataFormatada'] . ' às ' . $row['horaFormatada']);
                                            $linhaRow = htmlspecialchars($row['linhaNumero'] . (!empty($row['linhaDescricao']) ? ' - ' . $row['linhaDescricao'] : ''));
                                            $localRow = htmlspecialchars($row['localNome']);
                                            $pesqRow = htmlspecialchars($row['pesquisadorNome']);
                                            $prefRow = htmlspecialchars(formatarNumeroVeiculo($row['veiculoPrefixo']));
                                            $empRow = htmlspecialchars($row['empresaNome']);
                                        ?>
                                            <tr style="border-bottom: 1px solid #f1f5f9;" data-emb="<?php echo $emb; ?>" data-des="<?php echo $des; ?>" data-pax="<?php echo $pax; ?>" data-onibus="1" data-ocup-val="<?php echo $ocup; ?>" data-pesquisador="<?php echo htmlspecialchars($row['pesquisadorNome']); ?>" data-cargo="<?php echo htmlspecialchars(isset($row['pesquisadorCargo']) ? $row['pesquisadorCargo'] : 'Pesquisador'); ?>">
                                                <td style="padding: 10px 7px; text-align: center; font-weight: 700; color: #64748b; font-size: 0.82rem; white-space: nowrap;">
                                                    #<?php echo htmlspecialchars($row['idContagemExibir']); ?>
                                                </td>
                                                <td style="padding: 10px 8px; font-weight: 700; color: #1e3a8a; font-size: 0.82rem;">
                                                    <?php echo htmlspecialchars(!empty($row['pesquisaNome']) ? $row['pesquisaNome'] : ('Pesquisa #' . $row['idPesquisa'])); ?>
                                                </td>
                                                <td style="padding: 10px 7px; text-align: center; font-weight: 600; color: #475569; white-space: nowrap;">
                                                    <?php echo htmlspecialchars($row['dataFormatada']); ?>
                                                </td>
                                                <td style="padding: 10px 7px; text-align: center; font-weight: 700; color: #2563eb; white-space: nowrap;">
                                                    <?php echo htmlspecialchars($row['horaFormatada']); ?>
                                                </td>
                                                <td class="cell-dash-empresa" style="padding: 10px 8px; font-weight: 600; color: #334155;">
                                                    <?php echo htmlspecialchars($row['empresaNome']); ?>
                                                </td>
                                                <td style="padding: 10px 8px; font-weight: 600; color: #334155;">
                                                    <?php echo htmlspecialchars($row['localNome']); ?>
                                                </td>
                                                <td style="padding: 10px 8px; font-weight: 700; color: #0f172a;">
                                                    <?php echo htmlspecialchars($row['linhaNumero']); ?>
                                                    <?php if (!empty($row['linhaDescricao'])): ?>
                                                        <span style="font-size: 0.74rem; color: #64748b; font-weight: 500; display: block;"><?php echo htmlspecialchars($row['linhaDescricao']); ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="cell-dash-veiculo" style="padding: 10px 7px; font-weight: 600; color: #334155; white-space: nowrap;">
                                                    <?php echo htmlspecialchars(formatarNumeroVeiculo($row['veiculoPrefixo'])); ?>
                                                </td>
                                                <td style="padding: 10px 7px; text-align: center; white-space: nowrap;">
                                                    <?php if (!empty($row['sentido']) && in_array(strtolower((string)$row['sentido']), ['ida', 'volta'])): ?>
                                                        <span style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; <?php echo (strtolower((string)$row['sentido']) === 'volta') ? 'background: #fef3c7; color: #b45309; border: 1px solid #fde68a;' : 'background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;'; ?>">
                                                            <?php echo (strtolower((string)$row['sentido']) === 'volta') ? '🔄 Volta' : '➡️ Ida'; ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span style="color: #94a3b8; font-size: 0.85rem; font-weight: 500;">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding: 10px 7px; text-align: center; white-space: nowrap;">
                                                    <?php echo cbRenderBadgeOperacaoHtml($tipoOpT1); ?>
                                                </td>
                                                <td class="cell-dash-pax" style="padding: 10px 7px; text-align: right; font-weight: 800; color: #1d4ed8; white-space: nowrap; background: rgba(37,99,235,0.03);">
                                                    <?php echo number_format($pax, 0, ',', '.'); ?>
                                                </td>
                                                <td class="col-metric-ocup-cell" data-ocup="<?php echo $ocup; ?>%" data-media="<?php echo $ocup; ?>%" title="1 ônibus neste registro" style="padding: 10px 7px; text-align: center; font-weight: 800; font-size: 0.88rem; color: #0f172a; white-space: nowrap;">
                                                    <?php echo $ocup; ?>%
                                                </td>
                                                <?php if ($canViewAllContagens): ?>
                                                    <td style="padding: 10px 8px; font-weight: 600; color: #0f172a;">
                                                        <span style="display: inline-flex; align-items: center; gap: 6px;">
                                                            <span class="cb-avatar-initial" style="width: 22px; height: 22px; flex-shrink: 0; border-radius: 50%; background: #e0e7ff; color: #3730a3; display: inline-flex; align-items: center; justify-content: center; font-size: 0.7rem; font-weight: 700;">
                                                                <?php echo strtoupper(substr($row['pesquisadorNome'], 0, 1)); ?>
                                                            </span>
                                                            <span><?php echo htmlspecialchars($row['pesquisadorNome']); ?></span>
                                                        </span>
                                                    </td>
                                                <?php endif; ?>
                                                <?php if ($isAdmin || $isGerente || $isSupervisor): ?>
                                                    <td style="padding: 10px 8px; text-align: center; white-space: nowrap;">
                                                        <div style="position: relative; display: inline-flex; vertical-align: middle;">
                                                            <button type="button" 
                                                                    class="btn-edit-dash-row"
                                                                    onclick="abrirModalEdicaoDashboard(this)"
                                                                    data-id-contagem="<?php echo $idContagemRow; ?>"
                                                                    data-id-pesquisa="<?php echo $idPesquisaRow; ?>"
                                                                    data-id-vp="<?php echo $idVPRow; ?>"
                                                                    data-id-veiculo="<?php echo $idVeicRow; ?>"
                                                                    data-prefixo="<?php echo $prefRow; ?>"
                                                                    data-empresa="<?php echo $empRow; ?>"
                                                                    data-pax="<?php echo $pax; ?>"
                                                                    data-ocup="<?php echo $ocup; ?>"
                                                                    data-obs="<?php echo htmlspecialchars($obsText); ?>"
                                                                    data-obs-tipo-erro="<?php echo htmlspecialchars((string)($row['obs_tipo_erro'] ?? '')); ?>"
                                                                    data-obs-novo-veiculo="<?php echo (int)($row['obs_novo_id_veiculo'] ?? 0); ?>"
                                                                    data-obs-novo-veiculo-prefixo="<?php echo htmlspecialchars(!empty($row['obsNovoVeiculoPrefixo']) ? formatarNumeroVeiculo($row['obsNovoVeiculoPrefixo']) : ''); ?>"
                                                                    data-obs-nova-qtd="<?php echo ($row['obs_nova_quantidade'] !== null && $row['obs_nova_quantidade'] !== '') ? (int)$row['obs_nova_quantidade'] : ''; ?>"
                                                                    data-obs-status="<?php echo htmlspecialchars((string)($row['obs_status'] ?? '')); ?>"
                                                                    data-datahora="<?php echo $dataHoraRow; ?>"
                                                                    data-linha="<?php echo $linhaRow; ?>"
                                                                    data-local="<?php echo $localRow; ?>"
                                                                    data-pesquisador="<?php echo $pesqRow; ?>"
                                                                    title="Editar Ocupação e/ou Veículo"
                                                                    style="background: #ffffff; color: #2563eb; border: 1.5px solid #bfdbfe; padding: 5px 10px; border-radius: 8px; font-weight: 700; font-size: 0.78rem; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; box-shadow: 0 1px 3px rgba(37,99,235,0.08); transition: all 0.2s;">
                                                                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                                    <path d="M12 20h9"></path>
                                                                    <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"></path>
                                                                </svg>
                                                                <span>Editar</span>
                                                            </button>
                                                            <?php if ($temBolinhaVermelha): ?>
                                                                <span class="badge-dot-obs" title="<?php echo htmlspecialchars('Observação: ' . $obsText); ?>" style="position: absolute; top: -5px; right: -5px; width: 11px; height: 11px; background-color: #ef4444; border: 2px solid #ffffff; border-radius: 50%; box-shadow: 0 0 6px rgba(239, 68, 68, 0.85); animation: pulseDotObs 2s infinite; pointer-events: none; z-index: 2;"></span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                                <?php if (!empty($dadosTabelaLinhaVeiculoDataHora)): ?>
                                <tfoot style="border-top: 2px solid #cbd5e1; background: #f8fafc; font-weight: 800; font-size: 0.88rem;">
                                    <tr>
                                        <td colspan="9" class="foot-label-onibus" data-suffix="ônibus auditados" style="padding: 14px 12px; text-align: right; color: #0f172a; text-transform: uppercase; letter-spacing: 0.5px;">
                                            <span>📊 TOTAL GERAL (<?php echo number_format($t1TotalRegistros, 0, ',', '.'); ?> ônibus auditados):</span>
                                        </td>
                                        <td style="padding: 14px 10px; text-align: center; color: #64748b;">—</td>
                                        <td class="foot-val-pax" style="padding: 14px 10px; text-align: right; color: #1d4ed8; font-size: 1rem; background: #eff6ff;">
                                            <?php echo number_format($t1TotalPassageiros, 0, ',', '.'); ?>
                                        </td>
                                        <td class="col-metric-ocup-foot" title="Média de ocupação (%) nos ônibus exibidos" style="padding: 14px 10px; text-align: center; color: #1e3a8a; background: #eff6ff; font-size: 0.86rem; font-weight: 800; white-space: nowrap;">
                                            Média: <?php echo htmlspecialchars($t1_mediaPaxFmt); ?>
                                        </td>
                                        <?php if ($canViewAllContagens): ?>
                                            <td style="padding: 14px 10px; text-align: center; color: #64748b;">—</td>
                                        <?php endif; ?>
                                        <?php if ($isAdmin || $isGerente || $isSupervisor): ?>
                                            <td style="padding: 14px 10px; text-align: center; color: #64748b;">—</td>
                                        <?php endif; ?>
                                    </tr>
                                </tfoot>
                                <?php endif; ?>
                            </table>
                        </div>
                        <div id="tbl-t1-pagination" class="dash-pagination-container" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; padding: 14px 20px; border-top: 1px solid #e2e8f0; background: #ffffff; border-radius: 0 0 12px 12px;"></div>
</div> <!-- Fim de wrap-tabela-normal -->

<!-- ========================================== -->
<!-- WRAPPER: TABELA "VISÃO POR PESQUISA"      -->
<!-- NA VISÃO POR PESQUISA: NÃO APARECE O      -->
<!-- PESQUISADOR, APENAS O GERENTE!             -->
<!-- ========================================== -->
<?php if ($isAdmin || $isGerente || $isVisualizador || $isSupervisor): ?>
<div id="wrap-tabela-pesquisas" style="display: none; padding: 10px 12px 16px;">
    <div style="overflow-x: auto;">
        <table class="apps-table dash-fullfit-table" id="tbl-pesquisas" style="width: 100%; table-layout: auto; border-collapse: collapse; font-size: 0.85rem;">
            <thead>
                <tr style="border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.3px;">
                    <th style="padding: 10px 8px; text-align: left;">Pesquisa</th>
                    <th style="padding: 10px 8px; text-align: left; color: #0284c7;">Coordenador</th>
                    <th style="padding: 10px 8px; text-align: left;">Linhas</th>
                    <th style="padding: 10px 8px; text-align: left;">Locais</th>
                    <th style="padding: 10px 7px; text-align: center;">Transporte</th>
                    <th style="padding: 10px 7px; text-align: center;">Viagem</th>
                    <th style="padding: 10px 7px; text-align: right; color: #1d4ed8;">Passageiros</th>
                    <th style="padding: 10px 7px; text-align: center;">Status</th>
                    <th style="padding: 10px 8px; text-align: center;">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dadosTabelaPesquisas)): ?>
                    <tr><td colspan="9" style="text-align: center; padding: 30px; color: #94a3b8;">Nenhuma pesquisa localizada para o período selecionado.</td></tr>
                <?php else: ?>
                    <?php foreach ($dadosTabelaPesquisas as $pRow): ?>
                        <tr style="border-bottom: 1px solid #f1f5f9;">
                            <td style="padding: 10px 8px; font-weight: 700; color: #0f172a;">
                                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <span><?php echo htmlspecialchars($pRow['pesquisaNome']); ?></span>
                                    <?php if (($isAdmin || $isGerente || $isSupervisor) && !empty($pRow['obsGeraisPendentes'])): ?>
                                        <button type="button" onclick="abrirModalObsGeraisPesquisa(<?php echo (int)$pRow['idPesquisa']; ?>)" title="Há observação(ões) geral(is) pendente(s) para criar registro" style="display: inline-flex; align-items: center; gap: 5px; background: #fff1f2; color: #be123c; border: 1px solid #fecdd3; border-radius: 999px; padding: 2px 8px; font-size: 0.72rem; font-weight: 800; cursor: pointer;">
                                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #ef4444; display: inline-block; animation: pulseDotObs 2s infinite;"></span>
                                            <span><?php echo (int)$pRow['obsGeraisPendentes']; ?> Obs. Geral</span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size: 0.74rem; color: #94a3b8; font-weight: normal;">ID #<?php echo $pRow['idPesquisa']; ?></div>
                            </td>
                            <td style="padding: 10px 8px; font-weight: 700; color: #0284c7;">
                                👤 <?php echo htmlspecialchars($pRow['gerenteNome']); ?>
                            </td>
                            <td style="padding: 10px 8px; font-size: 0.82rem; color: #334155; max-width: 180px;">
                                <?php echo !empty($pRow['linhasStr']) ? htmlspecialchars($pRow['linhasStr']) : '<span style="color:#94a3b8;">Todas</span>'; ?>
                            </td>
                            <td style="padding: 10px 8px; font-size: 0.82rem; color: #334155; max-width: 180px;">
                                <?php echo !empty($pRow['locaisStr']) ? htmlspecialchars($pRow['locaisStr']) : '<span style="color:#94a3b8;">Todos</span>'; ?>
                            </td>
                            <td style="padding: 10px 7px; text-align: center;">
                                <span style="background: #eff6ff; color: #1d4ed8; padding: 3px 8px; border-radius: 6px; font-weight: 700; font-size: 0.75rem;">
                                    <?php echo strtoupper(htmlspecialchars($pRow['tipoTransporte'] ?? 'STCO')); ?>
                                </span>
                            </td>
                            <td style="padding: 10px 7px; text-align: center; font-size: 0.82rem;">
                                <?php echo !empty($pRow['viagem']) ? htmlspecialchars($pRow['viagem']) : '<span style="color:#94a3b8;">Livre</span>'; ?>
                            </td>
                            <td style="padding: 10px 7px; text-align: right; font-weight: 800; color: #1d4ed8; font-size: 0.95rem;">
                                <?php echo number_format((int)$pRow['totalPassageiros'], 0, ',', '.'); ?>
                            </td>
                            <td style="padding: 10px 7px; text-align: center;">
                                <?php if ($pRow['pesquisaStatus'] === 'em_andamento'): ?>
                                    <span style="background: #dcfce7; color: #15803d; padding: 4px 10px; border-radius: 999px; font-weight: 700; font-size: 0.74rem;">Em Andamento</span>
                                <?php else: ?>
                                    <span style="background: #f1f5f9; color: #64748b; padding: 4px 10px; border-radius: 999px; font-weight: 700; font-size: 0.74rem;">Concluída</span>
                                <?php endif; ?>
                            </td>
                            <td style="padding: 10px 8px; text-align: center; white-space: nowrap;">
                                <div style="display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; justify-content: center;">
                                    <button type="button" onclick="abrirModalRegistrosPesquisa(<?php echo (int)$pRow['idPesquisa']; ?>)" style="background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 4px 10px; border-radius: 6px; font-weight: 700; font-size: 0.76rem; cursor: pointer; display: inline-flex; align-items: center; gap: 4px;" title="Mostrar todos os lançamentos desta pesquisa">
                                        🔍 Ver Registros
                                    </button>
                                    <?php if ($isAdmin || ($isGerente && (int)$pRow['idGerente'] === $usuarioId) || $isSupervisor): ?>
                                        <button type="button" onclick="abrirModalEditarVinculosPesquisa(<?php echo (int)$pRow['idPesquisa']; ?>)" style="background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; padding: 4px 10px; border-radius: 6px; font-weight: 700; font-size: 0.76rem; cursor: pointer; display: inline-flex; align-items: center; gap: 4px;" title="Editar dados, observação geral e vínculos da pesquisa (mesmo após finalizada)">
                                            ✏️ Editar Pesquisa
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($pRow['pesquisaStatus'] === 'em_andamento' && ($isAdmin || ($isGerente && (int)$pRow['idGerente'] === $usuarioId))): ?>
                                        <form method="POST" action="index.php" style="display: inline-block; margin: 0;" onsubmit="return confirm('Deseja realmente FINALIZAR a pesquisa \'<?php echo addslashes($pRow['pesquisaNome']); ?>\'?');">
                                            <input type="hidden" name="action" value="finalizar_pesquisa_gerente">
                                            <input type="hidden" name="idPesquisa" value="<?php echo $pRow['idPesquisa']; ?>">
                                            <button type="submit" style="background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 4px 10px; border-radius: 6px; font-weight: 700; font-size: 0.76rem; cursor: pointer;">
                                                Encerrar
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
                    </div>

                    <!-- CONTAINER DE GRÁFICOS (SUBSTITUI A TABELA QUANDO O BOTÃO É PRESSIONADO - ADMIN, COORDENADOR E VISUALIZADOR) -->
                    <?php if ($isAdmin || $isVisualizador || $isGerente): ?>
                    <div id="container-dash-charts" class="dash-table-card panel-card" style="<?php echo ($visaoAtiva === 'graficos') ? 'display: block;' : 'display: none;'; ?> margin-bottom: 24px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; box-shadow: 0 4px 16px rgba(0,0,0,0.04); overflow: hidden;">
                        
                        <!-- Header da Área de Gráficos -->
                        <div class="panel-card-header" style="background: #ffffff; padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                            <div>
                                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                                    <span>📊 Visão Gráfica — Análise Operacional de Contagens</span>
                                </h3>
                                <p style="margin: 2px 0 0; font-size: 0.8rem; color: #64748b;">
                                    Detalhamento gráfico gerado com base nos filtros da pesquisa (Data, Horário, Linha e Veículo)
                                </p>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <!-- Botão de Exportação dos Gráficos (PDF e Imagem) -->
                                <div class="export-dropdown-wrapper" style="position: relative; display: inline-block;">
                                    <button type="button" onclick="toggleExportMenu('export-menu-graficos', event)" style="background: #2563eb; color: #ffffff; border: none; padding: 8px 14px; border-radius: 10px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(37,99,235,0.25); transition: all 0.15s ease;" onmouseover="this.style.background='#1d4ed8'" onmouseout="this.style.background='#2563eb'" title="Exportar Gráfico em PDF ou Imagem">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                                        <span>Exportar Gráfico</span>
                                        <span style="font-size: 0.68rem; margin-left: 2px;">▼</span>
                                    </button>
                                    <div id="export-menu-graficos" class="export-menu-box" style="display: none; position: absolute; right: 0; top: 115%; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 10px; box-shadow: 0 10px 25px rgba(0,0,0,0.12); min-width: 210px; z-index: 1000; padding: 6px 0;">
                                        <a href="javascript:void(0)" onclick="exportChartToPDF()" style="display: flex; align-items: center; gap: 8px; padding: 9px 14px; font-size: 0.83rem; color: #be123c; font-weight: 700; text-decoration: none; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                            📄 Exportar para PDF
                                        </a>
                                        <a href="javascript:void(0)" onclick="exportChartToImage('png')" style="display: flex; align-items: center; gap: 8px; padding: 9px 14px; font-size: 0.83rem; color: #15803d; font-weight: 700; text-decoration: none; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                            🖼️ Exportar como Imagem (PNG)
                                        </a>
                                    </div>
                                </div>

                                <!-- Botão Voltar para a Tabela -->
                                <button type="button" onclick="closeChartContainer()" style="background: #0f172a; color: #ffffff; border: none; padding: 8px 16px; border-radius: 10px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(15,23,42,0.2); transition: all 0.15s ease;" onmouseover="this.style.background='#1e293b'" onmouseout="this.style.background='#0f172a'">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                                    <span>Voltar para a Tabela</span>
                                </button>
                            </div>
                        </div>

                        <!-- Barra de Seleção com os 3 Tipos de Gráficos -->
                        <div style="background: #f8fafc; padding: 12px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <span style="font-size: 0.8rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.4px; margin-right: 4px;">Tipo de Gráfico:</span>
                                <button type="button" id="btnChartTypePie" onclick="selecionarTipoGrafico('pie')" class="cb-chart-tab-btn">
                                    <span>🍕 1. Embarque e Desembarque (Gráfico de Pizza)</span>
                                </button>
                                <button type="button" id="btnChartTypeLine" onclick="selecionarTipoGrafico('line')" class="cb-chart-tab-btn">
                                    <span>📈 2. Ocupação por Horário (Gráfico de Linhas)</span>
                                </button>
                                <button type="button" id="btnChartTypeBar" onclick="selecionarTipoGrafico('bar')" class="cb-chart-tab-btn">
                                    <span>📊 3. Ocupação por Linha (Gráfico de Barras)</span>
                                </button>
                            </div>
                            <div style="font-size: 0.78rem; color: #64748b; font-weight: 600;">
                                💡 Gráficos calculados a partir dos registros filtrados
                            </div>
                        </div>

                        <!-- ÁREA PRINCIPAL: FILTROS LATERAIS AO LADO DO GRÁFICO -->
                        <div class="dash-chart-split-container" style="display: flex; gap: 20px; align-items: flex-start; padding: 20px; flex-wrap: wrap;">
                            
                            <!-- COLUNA LATERAL DE FILTROS SIMPLES DO GRÁFICO (AO LADO DO GRÁFICO) -->
                            <div id="chart-sidebar-filters" style="width: 280px; min-width: 260px; flex-shrink: 0; background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 14px; padding: 16px; box-shadow: 0 1px 4px rgba(0,0,0,0.03); box-sizing: border-box;">
                                
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; padding-bottom: 10px; border-bottom: 1px solid #e2e8f0;">
                                    <div style="font-weight: 800; font-size: 0.88rem; color: #0f172a; display: flex; align-items: center; gap: 6px;">
                                        <span>🔍 Filtros do Gráfico</span>
                                    </div>
                                    <a href="index.php?tab=historico&visao=graficos&grafico_tipo=<?php echo htmlspecialchars($graficoTipoAtivo); ?>" style="font-size: 0.76rem; font-weight: 700; color: #dc2626; text-decoration: none;" title="Limpar todos os filtros">
                                        Limpar
                                    </a>
                                </div>

                                <form method="GET" action="index.php" id="form-filtros-grafico" style="display: flex; flex-direction: column; gap: 12px;">
                                    <input type="hidden" name="tab" value="historico">
                                    <input type="hidden" name="visao" value="graficos">
                                    <input type="hidden" name="grafico_tipo" id="input_side_grafico_tipo" value="<?php echo htmlspecialchars($graficoTipoAtivo); ?>">

                                    <!-- Preserva filtros avançados caso já tenham sido aplicados -->
                                    <input type="hidden" name="idEmpresa" value="<?php echo $filtroEmpresa ? $filtroEmpresa : ''; ?>">
                                    <input type="hidden" name="idVeiculo" value="<?php echo $filtroVeiculo ? $filtroVeiculo : ''; ?>">
                                    <input type="hidden" name="tipoOperacao" value="<?php echo htmlspecialchars($filtroTipoOp); ?>">
                                    <input type="hidden" name="idUsuario" value="<?php echo $filtroUsuario ? $filtroUsuario : ''; ?>">

                                    <!-- 0. Pesquisa -->
                                    <div style="display: flex; flex-direction: column; gap: 4px;">
                                        <label style="font-weight: 700; font-size: 0.78rem; color: #1e3a8a;">📋 Pesquisa</label>
                                        <div style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 8px; background: #ffffff; height: 38px; display: flex; align-items: center;">
                                            <select name="idPesquisa" id="side_select_idPesquisa" onchange="this.form.submit()" style="border: none; outline: none; background: transparent; font-size: 0.8rem; font-weight: 600; color: #1e293b; width: 100%; cursor: pointer;">
                                                <option value="">Todas as Pesquisas</option>
                                                <?php foreach ($pesquisasFiltroDisponiveis as $pf): ?>
                                                    <option value="<?php echo (int)$pf['idPesquisa']; ?>" <?php echo ($filtroPesquisa == $pf['idPesquisa']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($pf['nome'] ?? ('Pesquisa #' . $pf['idPesquisa'])); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- 1. Período (Dia) -->
                                    <div style="display: flex; flex-direction: column; gap: 4px;">
                                        <label style="font-weight: 700; font-size: 0.78rem; color: #1e3a8a;">📅 Período (Dia)</label>
                                        <div style="display: flex; gap: 6px; align-items: center;">
                                             <div style="flex: 1; border: 1px solid #cbd5e1; border-radius: 8px; padding: 4px 8px; background: #ffffff;">
                                                <span style="font-size: 0.64rem; color: #64748b; font-weight: 700; display: block;">Início</span>
                                                <input type="date" name="data_inicio" value="<?php echo htmlspecialchars($filtroDataInicio); ?>" <?php echo $pesqPeriodoMin !== '' ? 'min="' . htmlspecialchars($pesqPeriodoMin) . '"' : ''; ?> <?php echo $pesqPeriodoMax !== '' ? 'max="' . htmlspecialchars($pesqPeriodoMax) . '"' : ''; ?> style="border: none; outline: none; background: transparent; font-size: 0.78rem; font-weight: 600; color: #1e293b; width: 100%;">
                                            </div>
                                            <div style="flex: 1; border: 1px solid #cbd5e1; border-radius: 8px; padding: 4px 8px; background: #ffffff;">
                                                <span style="font-size: 0.64rem; color: #64748b; font-weight: 700; display: block;">Fim</span>
                                                <input type="date" name="data_fim" value="<?php echo htmlspecialchars($filtroDataFim); ?>" <?php echo $pesqPeriodoMin !== '' ? 'min="' . htmlspecialchars($pesqPeriodoMin) . '"' : ''; ?> <?php echo $pesqPeriodoMax !== '' ? 'max="' . htmlspecialchars($pesqPeriodoMax) . '"' : ''; ?> style="border: none; outline: none; background: transparent; font-size: 0.78rem; font-weight: 600; color: #1e293b; width: 100%;">
                                            </div>
                                        </div>
                                    </div>

                                    <!-- 2. Horário (Hora início e Hora fim) -->
                                    <div style="display: flex; flex-direction: column; gap: 4px;">
                                        <label style="font-weight: 700; font-size: 0.78rem; color: #1e3a8a;">⏰ Horário</label>
                                        <div style="display: flex; gap: 6px; align-items: center;">
                                            <div style="flex: 1; border: 1px solid #cbd5e1; border-radius: 8px; padding: 4px 8px; background: #ffffff;">
                                                <span style="font-size: 0.64rem; color: #64748b; font-weight: 700; display: block;">Hora início</span>
                                                <input type="time" name="hora_inicio" value="<?php echo htmlspecialchars($filtroHoraInicio); ?>" step="60" style="border: none; outline: none; background: transparent; font-size: 0.78rem; font-weight: 600; color: #1e293b; width: 100%;">
                                            </div>
                                            <div style="flex: 1; border: 1px solid #cbd5e1; border-radius: 8px; padding: 4px 8px; background: #ffffff;">
                                                <span style="font-size: 0.64rem; color: #64748b; font-weight: 700; display: block;">Hora fim</span>
                                                <input type="time" name="hora_fim" value="<?php echo htmlspecialchars($filtroHoraFim); ?>" step="60" style="border: none; outline: none; background: transparent; font-size: 0.78rem; font-weight: 600; color: #1e293b; width: 100%;">
                                            </div>
                                        </div>
                                    </div>

                                    <?php if (!$isVisualizador && !$isSupervisor): ?>
                                    <!-- 3. Linha (Seleção única para Pizza) -->
                                    <div id="side-filter-group-linha-single" style="display: <?php echo ($graficoTipoAtivo === 'bar' || $graficoTipoAtivo === 'line') ? 'none' : 'flex'; ?>; flex-direction: column; gap: 4px;">
                                        <label style="font-weight: 700; font-size: 0.78rem; color: #1e3a8a;">🚌 Linha</label>
                                        <div style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 8px; background: #ffffff; height: 38px; display: flex; align-items: center;">
                                            <select name="idLinha" id="side_select_idLinha" <?php echo ($graficoTipoAtivo === 'bar' || $graficoTipoAtivo === 'line') ? 'disabled' : ''; ?> style="border: none; outline: none; background: transparent; font-size: 0.8rem; font-weight: 600; color: #1e293b; width: 100%; cursor: pointer;">
                                                <option value="">Todas as Linhas</option>
                                                <?php foreach ($linhasDisponiveis as $l): ?>
                                                    <option value="<?php echo $l['idLinha']; ?>" <?php echo ($filtroLinha == $l['idLinha']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars(!empty($l['numero']) ? $l['numero'] . ' - ' . $l['descricao'] : 'Linha #' . $l['idLinha']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- 3. Comparar Linhas (Seleção múltipla para Gráficos de Linhas e Barras) -->
                                    <div id="side-filter-group-linhas-multi" style="display: <?php echo ($graficoTipoAtivo === 'bar' || $graficoTipoAtivo === 'line') ? 'flex' : 'none'; ?>; flex-direction: column; gap: 4px;">
                                        <div style="display: flex; justify-content: space-between; align-items: center;">
                                            <label style="font-weight: 700; font-size: 0.78rem; color: #1e3a8a;">🚌 Comparar Linhas</label>
                                            <span id="side-linhas-count-badge" style="font-size: 0.68rem; font-weight: 700; color: #2563eb; background: #eff6ff; padding: 2px 6px; border-radius: 10px; border: 1px solid #bfdbfe;">
                                                <?php echo count($filtroLinhasComparar); ?> selecionadas
                                            </span>
                                        </div>
                                        <div style="border: 1px solid #cbd5e1; border-radius: 8px; background: #ffffff; padding: 6px; max-height: 170px; overflow-y: auto; display: flex; flex-direction: column; gap: 3px;">
                                            <?php foreach ($linhasDisponiveis as $l): ?>
                                                <?php 
                                                    $isChecked = in_array((int)$l['idLinha'], $filtroLinhasComparar);
                                                    $lCode = !empty($l['numero']) ? $l['numero'] : 'Linha #' . $l['idLinha'];
                                                    $lDesc = !empty($l['descricao']) ? $l['descricao'] : (!empty($l['linha']) ? $l['linha'] : '');
                                                    $lFull = $lCode . ($lDesc ? ' - ' . $lDesc : '');
                                                ?>
                                                <label style="display: flex; align-items: center; gap: 7px; padding: 4px 6px; border-radius: 6px; font-size: 0.76rem; font-weight: 600; color: #1e293b; cursor: pointer; user-select: none; transition: background 0.15s;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='transparent'">
                                                    <input type="checkbox" name="linhas_comparar[]" value="<?php echo $l['idLinha']; ?>" class="chk-linha-comp" <?php echo ($graficoTipoAtivo !== 'bar' && $graficoTipoAtivo !== 'line') ? 'disabled' : ''; ?> <?php echo $isChecked ? 'checked' : ''; ?> onchange="limitarLinhasComparar(this)" style="width: 15px; height: 15px; accent-color: #2563eb; cursor: pointer;">
                                                    <span style="font-family: monospace; font-weight: 800; color: #1d4ed8; font-size: 0.8rem;"><?php echo htmlspecialchars($lCode); ?></span>
                                                    <span style="color: #64748b; font-size: 0.72rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 140px;" title="<?php echo htmlspecialchars($lFull); ?>">
                                                        <?php echo htmlspecialchars($lDesc); ?>
                                                    </span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                        <div style="font-size: 0.68rem; color: #64748b; line-height: 1.2;">
                                            💡 Escolha as linhas a comparar. Se nenhuma for marcada, exibe as linhas com maior fluxo.
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <!-- 4. Local (Exibido para o Gráfico de Passageiros por Horário) -->
                                    <div id="side-filter-group-local" style="display: <?php echo ($graficoTipoAtivo === 'line') ? 'flex' : 'none'; ?>; flex-direction: column; gap: 4px;">
                                        <label style="font-weight: 700; font-size: 0.78rem; color: #1e3a8a;">📍 Local</label>
                                        <div style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 8px; background: #ffffff; height: 38px; display: flex; align-items: center;">
                                            <select name="idLocal" id="side_select_idLocal" style="border: none; outline: none; background: transparent; font-size: 0.8rem; font-weight: 600; color: #1e293b; width: 100%; cursor: pointer;">
                                                <option value="">Todos os Locais</option>
                                                <?php foreach ($locaisDisponiveis as $loc): ?>
                                                    <option value="<?php echo $loc['idLocal']; ?>" <?php echo ($filtroLocal == $loc['idLocal']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($loc['local']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- Botão de Ação Filtrar -->
                                    <button type="submit" style="background: #2563eb; color: #ffffff; border: none; padding: 9px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; box-shadow: 0 2px 6px rgba(37,99,235,0.25);">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                                        <span>Filtrar</span>
                                    </button>

                                    <hr style="border: none; border-top: 1px dashed #cbd5e1; margin: 4px 0;">

                                    <!-- Botão Filtro Avançado -->
                                    <button type="button" onclick="abrirModalFiltrosAvancadosGrafico()" style="background: #ffffff; color: #1e293b; border: 1.5px solid #cbd5e1; padding: 9px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; transition: all 0.2s;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='#ffffff'">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                            <line x1="4" y1="21" x2="4" y2="14"></line><line x1="4" y1="10" x2="4" y2="3"></line><line x1="12" y1="21" x2="12" y2="12"></line><line x1="12" y1="8" x2="12" y2="3"></line><line x1="20" y1="21" x2="20" y2="16"></line><line x1="20" y1="12" x2="20" y2="3"></line><line x1="1" y1="14" x2="7" y2="14"></line><line x1="9" y1="8" x2="15" y2="8"></line><line x1="17" y1="16" x2="23" y2="16"></line>
                                        </svg>
                                        <span>Filtro Avançado</span>
                                    </button>
                                </form>
                            </div>

                            <!-- COLUNA DA DIREITA: INFORMAÇÕES DE INTERVALO, MÉTRICAS E GRÁFICO -->
                            <div style="flex: 1; min-width: 320px; display: flex; flex-direction: column; gap: 16px;">
                                
                                <!-- BANNER COM INTERVALO -->
                                <div id="chart-periodo-info-banner" style="background: #eff6ff; border: 1.5px solid #bfdbfe; border-radius: 12px; padding: 12px 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
                                    <div style="display: flex; align-items: center; gap: 8px; font-size: 0.86rem; color: #1e3a8a;">
                                        <span style="font-size: 1.2rem;">⏱️</span>
                                        <span id="chart-periodo-info-texto"><?php echo $textoPeriodoContando; ?></span>
                                    </div>
                                    <div style="font-size: 0.78rem; font-weight: 700; color: #2563eb; background: #ffffff; padding: 4px 12px; border-radius: 20px; border: 1px solid #bfdbfe;">
                                        <?php echo number_format($t1TotalRegistros, 0, ',', '.'); ?> contagens filtradas
                                    </div>
                                </div>

                                <!-- Cards Resumo de Embarque e Desembarque -->
                                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px;">
                                    <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 10px;">
                                        <div style="width: 38px; height: 38px; border-radius: 10px; background: #10b981; color: #ffffff; display: flex; align-items: center; justify-content: center; font-size: 1.15rem; font-weight: 800;">
                                            ↑
                                        </div>
                                        <div>
                                            <div style="font-size: 0.72rem; font-weight: 700; color: #047857; text-transform: uppercase;">Total de Embarques</div>
                                            <div id="chart-card-val-emb" style="font-size: 1.3rem; font-weight: 800; color: #065f46;">
                                                <?php echo number_format($t1TotalEmbarques, 0, ',', '.'); ?>
                                            </div>
                                            <div id="chart-card-pct-emb" style="font-size: 0.74rem; font-weight: 700; color: #059669;">
                                                <?php 
                                                    $totEmbDes = $t1TotalEmbarques + $t1TotalDesembarques;
                                                    echo ($totEmbDes > 0) ? round(($t1TotalEmbarques / $totEmbDes) * 100, 1) . '% do fluxo' : '0%';
                                                ?>
                                            </div>
                                        </div>
                                    </div>

                                    <div style="background: #fff1f2; border: 1px solid #fecdd3; border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 10px;">
                                        <div style="width: 38px; height: 38px; border-radius: 10px; background: #f43f5e; color: #ffffff; display: flex; align-items: center; justify-content: center; font-size: 1.15rem; font-weight: 800;">
                                            ↓
                                        </div>
                                        <div>
                                            <div style="font-size: 0.72rem; font-weight: 700; color: #be123c; text-transform: uppercase;">Total de Desembarques</div>
                                            <div id="chart-card-val-des" style="font-size: 1.3rem; font-weight: 800; color: #9f1239;">
                                                <?php echo number_format($t1TotalDesembarques, 0, ',', '.'); ?>
                                            </div>
                                            <div id="chart-card-pct-des" style="font-size: 0.74rem; font-weight: 700; color: #e11d48;">
                                                <?php 
                                                    echo ($totEmbDes > 0) ? round(($t1TotalDesembarques / $totEmbDes) * 100, 1) . '% do fluxo' : '0%';
                                                ?>
                                            </div>
                                        </div>
                                    </div>

                                    <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 10px;">
                                        <div style="width: 38px; height: 38px; border-radius: 10px; background: #2563eb; color: #ffffff; display: flex; align-items: center; justify-content: center; font-size: 1.15rem; font-weight: 800;">
                                            👥
                                        </div>
                                        <div>
                                            <div style="font-size: 0.72rem; font-weight: 700; color: #1d4ed8; text-transform: uppercase;">Fluxo Total Auditado</div>
                                            <div id="chart-card-val-tot" style="font-size: 1.3rem; font-weight: 800; color: #1e3a8a;">
                                                <?php echo number_format($totEmbDes, 0, ',', '.'); ?>
                                            </div>
                                            <div style="font-size: 0.74rem; font-weight: 700; color: #2563eb;">
                                                <?php echo number_format($t1TotalRegistros, 0, ',', '.'); ?> ônibus auditados
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Área de Exibição do Gráfico com Informações e Legendas à Esquerda -->
                                <div id="chart-main-card-wrap" style="min-height: 420px; background: #ffffff; border-radius: 14px; border: 1.5px solid #e2e8f0; padding: 18px; width: 100%; box-sizing: border-box; box-shadow: 0 2px 8px rgba(0,0,0,0.03);">
                                    
                                    <div id="chartPendingGenerate" style="display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; min-height: 380px; padding: 36px 20px; color: #475569; gap: 14px;">
                                        <div style="font-size: 3rem; line-height: 1;">📊</div>
                                        <h4 id="chartPendingTitle" style="margin: 0; font-size: 1.15rem; color: #0f172a; font-weight: 800;">Selecione um gráfico para gerar</h4>
                                        <p id="chartPendingDesc" style="margin: 0; max-width: 460px; font-size: 0.88rem; color: #64748b; line-height: 1.45;">
                                            Clique em um dos botões de tipo de gráfico acima (Pizza, Linhas ou Barras) e depois clique em Gerar Gráfico para visualizar cada gráfico separadamente.
                                        </p>
                                        <button type="button" id="btnGerarGraficoDashboard" onclick="gerarGraficoDashboard()" disabled style="background: #2563eb; color: #ffffff; border: none; padding: 12px 26px; border-radius: 10px; font-weight: 800; font-size: 0.95rem; opacity: 0.5; cursor: not-allowed; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 12px rgba(37,99,235,0.28); transition: all 0.15s ease;" onmouseover="if (!this.disabled) this.style.background='#1d4ed8'" onmouseout="this.style.background='#2563eb'">
                                            <span>Gerar Gráfico</span>
                                        </button>
                                    </div>

                                    <div id="chart-split-body" style="display: none; gap: 18px; align-items: stretch; flex-wrap: wrap;">
                                        
                                        <!-- PAINEL LATERAL ESQUERDO -->
                                        <div id="chart-info-panel-left" style="width: 285px; min-width: 260px; max-width: 320px; flex-shrink: 0; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px; box-sizing: border-box; display: flex; flex-direction: column; gap: 10px;">
                                        </div>

                                        <!-- ÁREA DO CANVAS -->
                                        <div id="chartCanvasWrapper" style="flex: 1; min-width: 340px; height: 430px; position: relative; display: flex; flex-direction: column; align-items: center; justify-content: center; transition: all 0.25s ease;">
                                            <canvas id="cbDashboardCanvas"></canvas>
                                            <div id="chart-glossario-footer" style="width: 100%; display: flex; justify-content: flex-end; align-items: center; gap: 12px; margin-top: 6px; padding-top: 4px; font-size: 0.68rem; color: #64748b; font-weight: 600; flex-wrap: wrap;">
                                                <span style="display: inline-flex; align-items: center; gap: 4px;">📖 <strong>Glossário de Termos:</strong></span>
                                                <span style="background: #f1f5f9; padding: 2px 6px; border-radius: 4px; border: 1px solid #e2e8f0;"><strong>pass.</strong> = passageiros</span>
                                                <span style="background: #ecfdf5; color: #065f46; padding: 2px 6px; border-radius: 4px; border: 1px solid #a7f3d0;"><strong>emb.</strong> = embarques (subida)</span>
                                                <span style="background: #fff1f2; color: #9f1239; padding: 2px 6px; border-radius: 4px; border: 1px solid #fecdd3;"><strong>des.</strong> = desembarques (descida)</span>
                                                <span style="background: #eff6ff; color: #1e40af; padding: 2px 6px; border-radius: 4px; border: 1px solid #bfdbfe;"><strong>ocup.</strong> = ocupação média do veículo (%)</span>
                                            </div>
                                        </div>

                                    </div>

                                    <div id="chartEmptyMessage" style="display: none; text-align: center; padding: 40px 20px; color: #64748b;">
                                        <div style="font-size: 3rem; margin-bottom: 12px;">📊</div>
                                        <h4 style="margin: 0 0 6px; font-size: 1.15rem; color: #1e293b; font-weight: 700;">Nenhum dado encontrado para os filtros selecionados</h4>
                                        <p style="margin: 0; font-size: 0.88rem;">Tente ajustar as datas, horários ou linhas no painel ao lado para gerar a visualização.</p>
                                    </div>
                                </div>

                            </div>

                        </div>

                    </div>
                    <?php endif; ?>

                </div>

            </div>

        </div>
    </div>

    <!-- MODAL DE SELEÇÃO MÚLTIPLA DE VEÍCULOS COM JANELA EXTERNA AO LADO -->
    <div class="modal-overlay" id="modalSelecaoVeiculos" style="display: none; align-items: center; justify-content: center; z-index: 99999; padding: 16px;">
        
        <!-- Wrapper que posiciona o Modal de Registro e a Janela de Escolhidos lado a lado -->
        <div style="display: flex; gap: 16px; align-items: flex-start; justify-content: center; max-width: 940px; width: 100%; flex-wrap: wrap;">

            <!-- JANELA 1: MODAL DE REGISTRO E PESQUISA DE VEÍCULOS -->
            <div class="modal-card" style="flex: 1; min-width: 320px; max-width: 580px; max-height: 85vh; display: flex; flex-direction: column; overflow: hidden; padding: 0; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35); background: #ffffff;">
                
                <!-- Header do Modal de Pesquisa -->
                <div class="modal-header" style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; margin-bottom: 0;">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <div style="width: 38px; height: 38px; border-radius: 10px; background: #eff6ff; color: #2563eb; display: flex; align-items: center; justify-content: center; font-size: 1.25rem;">
                            🚌
                        </div>
                        <div>
                            <div style="font-size: 1.05rem; font-weight: 700; color: #0f172a;">Pesquisar Veículos</div>
                            <div style="font-size: 0.8rem; color: #64748b;">Clique em um veículo para salvar automaticamente na fila</div>
                        </div>
                    </div>
                    <button type="button" onclick="closeModalVeiculos()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; padding: 4px; line-height: 1;">&times;</button>
                </div>

                <!-- Campo de Busca em Tempo Real -->
                <div style="padding: 14px 20px 10px; border-bottom: 1px solid #f1f5f9; background: #ffffff;">
                    <div style="position: relative;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #94a3b8;">
                            <circle cx="11" cy="11" r="8"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                        <input type="text" id="inputBuscaVeiculoModal" inputmode="numeric" placeholder="Digite os números do prefixo..." oninput="filtrarVeiculosModal(this.value)" autocomplete="off" style="width: 100%; padding: 10px 14px 10px 40px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.92rem; outline: none; box-sizing: border-box; transition: all 0.2s;">
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 8px; font-size: 0.8rem; color: #64748b; flex-wrap: wrap; gap: 6px;">
                        <span>Pesquisar veículos por prefixo:</span>
                        <div style="display: flex; gap: 10px; align-items: center;">
                            <button type="button" onclick="desmarcarTodosVeiculosModal()" style="background: none; border: none; color: #dc2626; font-size: 0.8rem; font-weight: 600; cursor: pointer; text-decoration: underline;">Limpar Seleção</button>
                        </div>
                    </div>
                </div>

                <!-- Lista Rolável de Veículos para Seleção -->
                <div id="lista-veiculos-modal" style="padding: 12px 20px; overflow-y: auto; flex: 1; max-height: 380px; display: flex; flex-direction: column; gap: 8px; background: #ffffff;">
                    <!-- Aviso exibido quando a busca está vazia (nenhum veículo exibido até o usuário digitar) -->
                    <div id="aviso-veiculos-digite" style="text-align: center; padding: 45px 15px; color: #64748b; font-size: 0.92rem;">
                        <div style="font-size: 2.5rem; margin-bottom: 10px; opacity: 0.85;">🔍</div>
                        <div style="font-weight: 700; color: #1e293b; font-size: 1rem; margin-bottom: 4px;">Digite os números do prefixo</div>
                        <p style="margin: 0; font-size: 0.82rem; color: #94a3b8;">Digite os números do prefixo para pesquisar e clicar no veículo.</p>
                    </div>

                    <?php foreach ($veiculosDisponiveis as $v): ?>
                        <?php 
                            $numFmt = htmlspecialchars(formatarNumeroVeiculo($v['prefixo']));
                            $pStr = htmlspecialchars($v['prefixo']);
                            $plStr = !empty($v['placa']) ? htmlspecialchars($v['placa']) : '';
                            $digitosPrefixo = preg_replace('/\D/', '', formatarNumeroVeiculo($v['prefixo']));
                        ?>
                        <div class="item-veiculo-modal" 
                             data-id="<?php echo $v['idVeiculo']; ?>" 
                             data-prefixo="<?php echo $pStr; ?>" 
                             data-placa="<?php echo $plStr; ?>" 
                             data-prefixo-digitos="<?php echo $digitosPrefixo; ?>" 
                             data-search="<?php echo $digitosPrefixo; ?>" 
                             onclick="adicionarESalvarVeiculoModal(this)"
                             style="display: none; align-items: center; justify-content: space-between; padding: 10px 14px; border: 1.5px solid #e2e8f0; border-radius: 10px; cursor: pointer; transition: all 0.15s; background: #ffffff; user-select: none;">
                            <div style="display: flex; align-items: center; gap: 12px;">
                                <input type="radio" name="radio_veiculo_candidato" class="radio-veiculo-modal" value="<?php echo $v['idVeiculo']; ?>" data-prefixo="<?php echo $pStr; ?>" data-placa="<?php echo $plStr; ?>" style="width: 19px; height: 19px; accent-color: #2563eb; cursor: pointer;">
                                <div>
                                    <div style="font-weight: 700; font-size: 0.94rem; color: #1e293b;">
                                        <span class="prefixo-destaque" style="color: #2563eb;"><?php echo $numFmt; ?></span>
                                    </div>
                                    <?php if ($plStr): ?>
                                        <div style="font-size: 0.78rem; color: #64748b;">
                                            Placa: <?php echo $plStr; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <span class="badge-veiculo-checked" style="display: none; font-size: 0.75rem; font-weight: 700; color: #16a34a; background: #dcfce7; padding: 4px 9px; border-radius: 6px; border: 1px solid #bbf7d0;">
                                    ✓ Salvo
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div id="aviso-veiculos-nenhum" style="display: none; text-align: center; padding: 35px 10px; color: #94a3b8; font-size: 0.88rem;">
                        Nenhum veículo encontrado com esses números no prefixo.
                    </div>
                </div>

                <!-- Rodapé do Modal Principal -->
                <div style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; flex-wrap: wrap; gap: 10px;">
                    <div id="info-veiculo-escolhido" style="font-size: 0.85rem; color: #64748b; font-weight: 600;">
                        Escolha um veículo acima para salvar automaticamente na fila
                    </div>
                    <button type="button" onclick="closeModalVeiculos()" style="padding: 9px 18px; background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 700; cursor: pointer; transition: all 0.2s;" onmouseover="this.style.background='#e2e8f0';" onmouseout="this.style.background='#f1f5f9';">
                        Sair
                    </button>
                </div>
            </div>

            <!-- JANELA 2: JANELA EXTERNA AO LADO DO MODAL COM OS VEÍCULOS SALVOS -->
            <div id="janela-externa-veiculos-selecionados" style="width: 320px; max-height: 85vh; background: #ffffff; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35); display: flex; flex-direction: column; overflow: hidden; border: 1.5px solid #bfdbfe; flex-shrink: 0;">
                
                <!-- Cabeçalho da Janela Externa -->
                <div style="padding: 16px 18px; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <span style="font-size: 1.25rem;">📋</span>
                        <div>
                            <div style="font-weight: 800; font-size: 0.94rem; color: #1e3a8a;">Veículos na Fila</div>
                            <div style="font-size: 0.74rem; color: #16a34a; font-weight: 700;">Salvos automaticamente ao escolher</div>
                        </div>
                    </div>
                    <span id="badge-lateral-qtd" style="background: #2563eb; color: #ffffff; padding: 3px 9px; border-radius: 9999px; font-size: 0.78rem; font-weight: 800; box-shadow: 0 1px 3px rgba(37,99,235,0.3);">0</span>
                </div>

                <!-- Lista dos Veículos Registrados na Janela Externa -->
                <div id="lista-veiculos-selecionados-lateral" style="padding: 12px 14px; overflow-y: auto; flex: 1; max-height: 360px; display: flex; flex-direction: column; gap: 8px; background: #f8fafc;">
                    <div id="vazio-lateral-hint" style="text-align: center; padding: 35px 15px; color: #94a3b8; font-size: 0.84rem;">
                        <div style="font-size: 2.2rem; margin-bottom: 8px; opacity: 0.6;">📋</div>
                        <strong style="color: #64748b;">Nenhum veículo na fila</strong>
                        <p style="margin: 6px 0 0; font-size: 0.78rem; color: #94a3b8; line-height: 1.4;">
                            Pesquise e clique no veículo ao lado para salvá-lo automaticamente aqui.
                        </p>
                    </div>
                </div>

                <!-- Rodapé da Janela Externa -->
                <div style="padding: 10px 16px; border-top: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center;">
                    <button type="button" onclick="desmarcarTodosVeiculosModal(true)" style="background: none; border: none; color: #dc2626; font-size: 0.76rem; font-weight: 700; cursor: pointer; text-decoration: underline;">Limpar Fila</button>
                    <span id="txt-modal-veiculos-selecionados" style="font-size: 0.76rem; font-weight: 700; color: #2563eb;">0 salvo(s)</span>
                </div>
            </div>

        </div>
    </div>

    <!-- MODAL DE ALTERAR LINHA, VEÍCULO E TURNO DURANTE A CONTAGEM -->
    <div class="modal-overlay" id="alterarLinhaVeiculoModal">
        <div class="modal-card">
            <div class="modal-header">
                <div class="modal-title">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22" style="color: #2563eb;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10" />
                    </svg>
                    Alterar Dados da Sessão (Linha, Veículo, Tempo e Turno)
                </div>
                <button type="button" onclick="closeAlterarLinhaVeiculoModal()" style="background: none; border: none; font-size: 1.5rem; color: #94a3b8; cursor: pointer;">&times;</button>
            </div>

            <form id="alterarLinhaVeiculoForm" onsubmit="submitAlterarLinhaVeiculo(event)">
                <?php
                    $linhasSessaoAtiva = $linhasDisponiveis;
                    if ($sessaoAtiva) {
                        try {
                            $idPesqSessModal = (int)($sessaoAtiva['idPesquisa'] ?? $sessaoAtiva['idContagem'] ?? 0);
                            if ($idPesqSessModal > 0) {
                                $stmtLSess = $pdo->prepare("SELECT l.idLinha, l.numero, l.descricao FROM cb_pesquisa_linhas pl JOIN cb_linha l ON pl.idLinha = l.idLinha WHERE pl.idPesquisa = ? AND l.ativo = 1 ORDER BY l.numero ASC");
                                $stmtLSess->execute([$idPesqSessModal]);
                                $resLSess = $stmtLSess->fetchAll(PDO::FETCH_ASSOC);
                                if (!empty($resLSess)) $linhasSessaoAtiva = $resLSess;
                            }
                        } catch (\Exception $exLS) {}
                    }
                ?>
                <div style="margin-bottom: 16px;">
                    <label style="font-weight: 600; font-size: 0.88rem; color: #334155; display: block; margin-bottom: 6px;">Linha da Pesquisa <span style="color: #dc2626;">*</span>:</label>
                    <select id="editIdLinha" required class="form-select-custom" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-weight: 700; font-size: 0.92rem; color: #000000; background: #ffffff; cursor: pointer; outline: none;">
                        <?php foreach ($linhasSessaoAtiva as $lsOpt): ?>
                            <option value="<?php echo (int)$lsOpt['idLinha']; ?>" <?php echo ($sessaoAtiva && (int)$sessaoAtiva['idLinha'] === (int)$lsOpt['idLinha']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars(!empty($lsOpt['numero']) ? ($lsOpt['numero'] . (!empty($lsOpt['descricao']) ? ' - ' . $lsOpt['descricao'] : '')) : ('Linha #' . $lsOpt['idLinha'])); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="margin-bottom: 16px;">
                    <label style="font-weight: 600; font-size: 0.88rem; color: #334155; display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                        <span>Veículo <span style="color: #dc2626;">*</span>:</span>
                    </label>
                    <select id="editIdVeiculo" required class="form-select-custom cb-searchable-select" data-maxlength="5" data-placeholder="Digite o número do veículo (até 5 dígitos)...">
                        <option value="">-- Selecione o Veículo --</option>
                        <?php foreach ($veiculosDisponiveis as $v): ?>
                            <?php 
                                if ($sessaoAtiva && !empty($sessaoAtiva['tipoTransporte'])) {
                                    if (!veiculoCorrespondeTipoTransporte($v['prefixo'], $sessaoAtiva['tipoTransporte'])) {
                                        continue;
                                    }
                                }
                            ?>
                            <option value="<?php echo $v['idVeiculo']; ?>" <?php echo ($sessaoAtiva && $sessaoAtiva['idVeiculo'] == $v['idVeiculo']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars(formatarNumeroVeiculo($v['prefixo'])); ?> <?php echo !empty($v['placa']) ? '('.htmlspecialchars($v['placa']).')' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="margin-bottom: 16px;">
                    <label style="font-weight: 600; font-size: 0.88rem; color: #334155; display: block; margin-bottom: 6px;">Condição do Tempo <span style="color: #dc2626;">*</span>:</label>
                    <select id="editCondTempo" required class="form-select-custom" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-weight: 700; font-size: 0.92rem; color: #000000; background: #ffffff; cursor: pointer; outline: none;">
                        <?php $tempoAtivModal = $sessaoAtiva['condTempo'] ?? 'Bom'; ?>
                        <option value="Bom" <?php echo (strcasecmp($tempoAtivModal, 'Bom') === 0) ? 'selected' : ''; ?>>☀️ Bom</option>
                        <option value="Nublado" <?php echo (strcasecmp($tempoAtivModal, 'Nublado') === 0) ? 'selected' : ''; ?>>☁️ Nublado</option>
                        <option value="Chuva Leve" <?php echo (strcasecmp($tempoAtivModal, 'Chuva Leve') === 0) ? 'selected' : ''; ?>>🌦️ Chuva Leve</option>
                        <option value="Chuva Densa" <?php echo (strcasecmp($tempoAtivModal, 'Chuva Densa') === 0) ? 'selected' : ''; ?>>⛈️ Chuva Densa</option>
                    </select>
                </div>

                <div style="margin-bottom: 24px;">
                    <label style="font-weight: 600; font-size: 0.88rem; color: #334155; display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                        <span>Turno da Sessão <span style="color: #dc2626;">*</span>:</span>
                    </label>
                    <select id="editTurno" required class="form-select-custom" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-weight: 700; font-size: 0.92rem; color: #000000; background: #ffffff; cursor: pointer; outline: none;">
                        <option value="Matutino" <?php echo ($sessaoAtiva && strcasecmp((string)($sessaoAtiva['turno'] ?? ''), 'Matutino') === 0) ? 'selected' : ''; ?>>Matutino</option>
                        <option value="Vespertino" <?php echo ($sessaoAtiva && strcasecmp((string)($sessaoAtiva['turno'] ?? ''), 'Vespertino') === 0) ? 'selected' : ''; ?>>Vespertino</option>
                        <option value="Noturno" <?php echo ($sessaoAtiva && strcasecmp((string)($sessaoAtiva['turno'] ?? ''), 'Noturno') === 0) ? 'selected' : ''; ?>>Noturno</option>
                    </select>
                </div>

                <div style="display: flex; gap: 12px; justify-content: flex-end;">
                    <button type="button" onclick="closeAlterarLinhaVeiculoModal()" style="padding: 10px 18px; background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; border-radius: 10px; font-weight: 600; cursor: pointer;">
                        Cancelar
                    </button>
                    <button type="submit" style="padding: 10px 18px; background: #2563eb; color: #ffffff; border: none; border-radius: 10px; font-weight: 700; cursor: pointer;">
                        Salvar Alterações
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL DE CADASTRO RÁPIDO DE NOVO VEÍCULO DURANTE A CONTAGEM -->
    <div class="modal-overlay" id="modalCadastrarNovoVeiculoContagem" style="display: none; align-items: center; justify-content: center; z-index: 100000; padding: 16px;">
        <div class="modal-card" style="max-width: 460px; width: 95vw; background: #ffffff; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25); border: 1px solid #e2e8f0;">
            <div class="modal-header" style="padding: 18px 22px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                <div class="modal-title" style="display: flex; align-items: center; gap: 10px; font-weight: 800; color: #0f172a;">
                    <span style="font-size: 1.3rem;">🚌</span>
                    <span>Cadastrar Novo Veículo</span>
                </div>
                <button type="button" onclick="fecharModalNovoVeiculoContagem()" style="background: none; border: none; font-size: 1.5rem; color: #94a3b8; cursor: pointer;">&times;</button>
            </div>

            <form id="formCadastrarNovoVeiculoContagem" onsubmit="salvarNovoVeiculoContagem(event)" style="padding: 20px 22px;">
                <p style="margin: 0 0 16px; font-size: 0.86rem; color: #475569; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 10px; padding: 10px 12px;">
                    Veículo não cadastrado no sistema. Preencha os dados abaixo para adicioná-lo à tabela de veículos e selecionar na contagem.
                </p>

                <div style="margin-bottom: 14px;">
                    <label for="novoVeicPrefixo" style="font-weight: 700; font-size: 0.86rem; color: #334155; display: block; margin-bottom: 6px;">
                        Prefixo / Número de Ordem <span style="color: #dc2626;">*</span>
                    </label>
                    <input type="text" id="novoVeicPrefixo" required maxlength="30" placeholder="Ex: 1001" autocomplete="off" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.95rem; font-weight: 700; box-sizing: border-box; outline: none;">
                </div>

                <div style="margin-bottom: 14px;">
                    <label for="novoVeicPlaca" style="font-weight: 700; font-size: 0.86rem; color: #334155; display: block; margin-bottom: 6px;">
                        Placa (Opcional)
                    </label>
                    <input type="text" id="novoVeicPlaca" maxlength="10" placeholder="AAA-9X99" autocomplete="off" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.95rem; font-family: monospace; font-weight: 700; text-transform: uppercase; box-sizing: border-box; outline: none;">
                </div>

                <div style="margin-bottom: 20px;">
                    <label for="novoVeicEmpresa" style="font-weight: 700; font-size: 0.86rem; color: #334155; display: block; margin-bottom: 6px;">
                        Empresa / Cooperativa (Opcional)
                    </label>
                    <select id="novoVeicEmpresa" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.9rem; color: #0f172a; background: #ffffff; box-sizing: border-box; outline: none;">
                        <option value="">-- Não informada --</option>
                        <?php foreach ($empresasDisponiveis as $empItem): ?>
                            <?php $empName = !empty($empItem['nome']) ? $empItem['nome'] : (!empty($empItem['nomeEmpresa']) ? $empItem['nomeEmpresa'] : 'Empresa #'.$empItem['idEmpresa']); ?>
                            <option value="<?php echo (int)$empItem['idEmpresa']; ?>"><?php echo htmlspecialchars($empName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" onclick="fecharModalNovoVeiculoContagem()" style="padding: 10px 16px; background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; border-radius: 10px; font-weight: 700; cursor: pointer;">
                        Cancelar
                    </button>
                    <button type="submit" id="btnSalvarNovoVeiculoContagem" style="padding: 10px 18px; background: #16a34a; color: #ffffff; border: none; border-radius: 10px; font-weight: 700; cursor: pointer;">
                        Cadastrar e Usar Veículo
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL DE EXTRATO DETALHADO DO HISTÓRICO DE UMA SESSÃO -->
    <div class="modal-overlay" id="historyDetailsModal">
        <div class="modal-card" style="max-width: 1200px; width: 95vw; max-height: 90vh; overflow-y: auto;">
            <div class="modal-header">
                <div class="modal-title">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22" style="color: #0054A6;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5A3.375 3.375 0 0 0 10.125 2.25H8.25m0 12.75h7.5m-7.5 3h7.5M6 20.25a2.25 2.25 0 0 1-2.25-2.25V6c0-1.242 1.008-2.25 2.25-2.25h4.125c.621 0 1.125.504 1.125 1.125V6.75A2.25 2.25 0 0 0 13.5 9h2.25c.621 0 1.125.504 1.125 1.125v8.625A2.25 2.25 0 0 1 14.625 21H6Z" />
                    </svg>
                    Extrato Detalhado da Contagem <span id="histDetailId" style="color: #0054A6;">#--</span>
                </div>
                <button type="button" onclick="closeHistoryDetailsModal()" style="background: none; border: none; font-size: 1.5rem; color: #94a3b8; cursor: pointer;">&times;</button>
            </div>

            <div id="histModalContent">
                <div style="text-align: center; padding: 30px; color: #64748b;">Carregando detalhes...</div>
            </div>

            <div style="display: flex; justify-content: flex-end; margin-top: 20px; padding-top: 16px; border-top: 1px solid #e2e8f0;">
                <button type="button" onclick="closeHistoryDetailsModal()" style="padding: 10px 20px; background: #0f172a; color: #ffffff; border: none; border-radius: 10px; font-weight: 600; cursor: pointer;">
                    Fechar Extrato
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL DE VISÃO EXPANDIDA DA TABELA DE REGISTROS DA SESSÃO -->
    <div class="modal-overlay" id="expandLogsModal">
        <div class="modal-card" style="max-width: 1380px; width: 96vw; max-height: 94vh; display: flex; flex-direction: column; overflow: hidden; padding: 24px;">
            <div class="modal-header" style="margin-bottom: 16px; padding-bottom: 16px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                <div class="modal-title" style="display: flex; align-items: center; gap: 10px; font-size: 1.15rem; font-weight: 700; color: #0f172a;">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22" style="color: #2563eb;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15" />
                    </svg>
                    <span>Registros Recentes desta Sessão — Visão Expandida</span>
                </div>
                <button type="button" onclick="closeExpandLogsModal()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>

            <!-- FILTRO / BUSCA RÁPIDA NO MODAL EXPANDIDO -->
            <div style="margin-bottom: 16px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                <div style="position: relative; flex: 1; min-width: 240px;">
                    <input type="text" id="expandLogSearch" onkeyup="filterExpandLogsTable(this.value)" placeholder="🔍 Pesquisar por horário, operação, justificativa ou características..." style="width: 100%; padding: 10px 14px 10px 38px; border: 1px solid #cbd5e1; border-radius: 10px; font-size: 0.88rem; outline: none; transition: all 0.2s;" onfocus="this.style.borderColor='#2563eb';" onblur="this.style.borderColor='#cbd5e1';">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18" style="position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #94a3b8;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                    </svg>
                </div>
                <button type="button" onclick="salvarContagemAtiva()" style="background: #2563eb; color: #ffffff; border: none; padding: 10px 18px; border-radius: 10px; font-weight: 700; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; gap: 6px;">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" width="16" height="16">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17.593 3.322c.11.128.19.278.234.442l.7 2.622A2.25 2.25 0 0 1 16.34 9H7.66a2.25 2.25 0 0 1-2.187-2.616l.7-2.622a2.25 2.25 0 0 1 .476-.884l1.5-1.5A2.25 2.25 0 0 1 9.75 1h4.5c.597 0 1.17.238 1.591.659l1.752 1.663zM12 12a3 3 0 1 0 0 6 3 3 0 0 0 0-6z" />
                    </svg>
                    <span>Salvar Agora</span>
                </button>
            </div>

            <!-- CONTÊINER DA TABELA EXPANDIDA -->
            <div style="flex: 1; overflow-y: auto; overflow-x: auto; border: 1px solid #e2e8f0; border-radius: 12px; background: #ffffff;">
                <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 0.92rem;">
                    <thead style="position: sticky; top: 0; background: #f8fafc; z-index: 1;">
                        <tr style="border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px;">
                            <th style="padding: 14px 16px; width: 120px;">Horário</th>
                            <th style="padding: 14px 16px; width: 160px;">Veículo</th>
                            <th style="padding: 14px 16px; width: 140px;">Quantidade</th>
                            <th style="padding: 14px 16px;">Observação / Status</th>
                            <th style="padding: 14px 16px; text-align: center; width: 140px;">Observação</th>
                        </tr>
                    </thead>
                    <tbody id="expandLogsTableBody">
                        <?php if (count($registrosSessao) === 0): ?>
                            <tr>
                                <td colspan="5" style="padding: 32px; text-align: center; color: #94a3b8;">
                                    Nenhum registro efetuado ainda nesta sessão.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($registrosSessao as $reg): 
                                $temObsSessExp = !empty($reg['observacao']);
                                $obsSessTxtExp = $temObsSessExp ? (string)$reg['observacao'] : '';
                                $regIdContExp = (int)$reg['idContagem'];
                                $regHoraExp = $reg['horaFormatada'];
                                $regVeicExp = !empty($reg['veiculoPrefixo']) ? formatarNumeroVeiculo($reg['veiculoPrefixo']) : (!empty($reg['veiculoPlaca']) ? $reg['veiculoPlaca'] : 'S/ Veículo');
                            ?>
                                <tr style="border-bottom: 1px solid #f1f5f9;" id="row-expand-sessao-<?php echo $regIdContExp; ?>">
                                    <td style="padding: 14px 16px; font-weight: 600; color: #475569; white-space: nowrap;">
                                        <?php echo htmlspecialchars($reg['horaFormatada']); ?>
                                    </td>
                                    <td style="padding: 14px 16px;">
                                        <?php if (!empty($reg['veiculoPrefixo'])): ?>
                                            <span style="display: inline-flex; align-items: center; gap: 6px; background: #eff6ff; color: #1e40af; border: 1px solid #dbeafe; padding: 4px 10px; border-radius: 6px; font-size: 0.88rem; font-weight: 700;">
                                                🚌 <?php echo htmlspecialchars(formatarNumeroVeiculo($reg['veiculoPrefixo'])); ?>
                                            </span>
                                        <?php elseif (!empty($reg['veiculoPlaca'])): ?>
                                            <span style="display: inline-flex; align-items: center; gap: 5px; background: #f8fafc; color: #475569; border: 1px solid #cbd5e1; padding: 4px 10px; border-radius: 6px; font-size: 0.85rem; font-weight: 600;">
                                                <?php echo htmlspecialchars($reg['veiculoPlaca']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: #94a3b8; font-size: 0.84rem;">Não informado</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 16px; font-weight: 800; font-size: 1.1rem; color: <?php echo (float)$reg['quantidade'] >= 0 ? '#2563eb' : '#dc2626'; ?>;">
                                        <?php 
                                            if ((float)$reg['quantidade'] >= 0) {
                                                echo (isset($tipoCont) && stripos($tipoCont, 'perc') !== false) 
                                                    ? calcPercentualStr($reg['quantidade'], $reg['veiculoCapacidade'] ?? null) . ' (' . (int)$reg['quantidade'] . ' pas.)' 
                                                    : (int)$reg['quantidade'] . ' pas.';
                                            } else {
                                                echo (int)$reg['quantidade'];
                                            }
                                        ?>
                                    </td>
                                    <td style="padding: 14px 16px; color: #1e293b; line-height: 1.5; font-size: 0.92rem;">
                                        <?php 
                                            if ((float)$reg['quantidade'] >= 0 || (!empty($reg['justificativa']) && strpos($reg['justificativa'], 'Operação Salva.') === 0)) {
                                                echo '<span style="color: #15803d; font-weight: 600;">✓ Contagem salva</span>';
                                            } elseif (!empty($reg['justificativa'])) {
                                                echo htmlspecialchars($reg['justificativa']);
                                            } else {
                                                echo '<em style="color:#a1a1aa;">Contagem direta</em>';
                                            }
                                        ?>
                                    </td>
                                    <td style="padding: 14px 16px; text-align: center;">
                                        <?php
                                            $obsStatusSessExp = strtolower(trim((string)($reg['obs_status'] ?? '')));
                                            $obsColorSessExp = ($obsStatusSessExp === 'aceita') ? '#22c55e' : '#ef4444';
                                            $obsTitleSessExp = ($obsStatusSessExp === 'aceita') ? 'Observação aceita' : (($obsStatusSessExp === 'rejeitada') ? 'Observação recusada' : 'Observação aguardando decisão');
                                        ?>
                                        <div style="display: inline-flex; align-items: center; gap: 6px; justify-content: center;">
                                            <button type="button" 
                                                    class="btn-obs-sessao <?php echo $temObsSessExp ? 'has-obs' : ''; ?>"
                                                    onclick="abrirModalObservacaoSessao(this)"
                                                    data-id="<?php echo $regIdContExp; ?>"
                                                    data-obs="<?php echo htmlspecialchars($obsSessTxtExp, ENT_QUOTES, 'UTF-8'); ?>"
                                                    data-hora="<?php echo htmlspecialchars($regHoraExp, ENT_QUOTES, 'UTF-8'); ?>"
                                                    data-veiculo="<?php echo htmlspecialchars($regVeicExp, ENT_QUOTES, 'UTF-8'); ?>" data-tipo-transporte="<?php echo htmlspecialchars($sessaoAtiva['tipoTransporte'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" data-tipo-contagem="<?php echo htmlspecialchars($sessaoAtiva['tipoContagem'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                                    title="<?php echo $temObsSessExp ? htmlspecialchars('Observação: ' . $obsSessTxtExp) : 'Adicionar observação a este registro'; ?>"
                                                    style="background: <?php echo $temObsSessExp ? '#eff6ff' : '#f8fafc'; ?>; color: <?php echo $temObsSessExp ? '#1d4ed8' : '#475569'; ?>; border: 1.5px solid <?php echo $temObsSessExp ? '#93c5fd' : '#cbd5e1'; ?>; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: all 0.2s;">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M12 20h9"></path>
                                                    <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"></path>
                                                </svg>
                                                <span><?php echo $temObsSessExp ? 'Obs Salva ✎' : 'Observação'; ?></span>
                                            </button>
                                            <?php if ($temObsSessExp): ?>
                                                <span class="obs-status-sinalizador" title="<?php echo htmlspecialchars($obsTitleSessExp, ENT_QUOTES, 'UTF-8'); ?>" style="width: 12px; height: 12px; border-radius: 50%; background: <?php echo $obsColorSessExp; ?>; display: inline-block; flex-shrink: 0; border: 2px solid #ffffff; box-shadow: 0 0 0 1px <?php echo $obsColorSessExp; ?>;"></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 16px; padding-top: 14px; border-top: 1px solid #e2e8f0; font-size: 0.85rem; color: #64748b;">
                <div>💡 Esta visão expandida permite visualizar todas as informações e justificativas longas sem cortes.</div>
                <button type="button" onclick="closeExpandLogsModal()" style="padding: 10px 22px; background: #0f172a; color: #ffffff; border: none; border-radius: 10px; font-weight: 600; cursor: pointer;">
                    Fechar Visão Expandida
                </button>
            </div>
        </div>
    </div>

    <!-- 1. MODAL DE INSERÇÃO / EDIÇÃO DE OBSERVAÇÃO DO REGISTRO DA SESSÃO -->
    <div class="modal-overlay" id="modalObservacaoSessao" style="display: none; align-items: center; justify-content: center; z-index: 99999; padding: 16px; background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px);">
        <div class="modal-card" style="max-width: 480px; width: 100%; border-radius: 16px; background: #ffffff; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.3); overflow: hidden; display: flex; flex-direction: column; border: 1px solid #e2e8f0;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 36px; height: 36px; border-radius: 10px; background: #eff6ff; color: #2563eb; display: flex; align-items: center; justify-content: center; font-size: 1.15rem;">
                        📝
                    </div>
                    <div>
                        <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700; color: #0f172a;" id="modalObsSessaoTitulo">Observação do Registro</h3>
                        <span style="font-size: 0.78rem; color: #64748b;" id="modalObsSessaoSubtitulo">Registro da Sessão</span>
                    </div>
                </div>
                <button type="button" onclick="fecharModalObservacaoSessao()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>

            <div style="padding: 20px;">
                <input type="hidden" id="modalObsIdContagem" value="">
                
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 14px; font-size: 0.82rem; color: #475569; margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                    <div><strong>Horário:</strong> <span id="modalObsInfoHora" style="color: #2563eb; font-weight: 700;">-</span></div>
                    <div><strong>Veículo:</strong> <span id="modalObsInfoVeiculo" style="color: #0f172a; font-weight: 700;">-</span></div>
                </div>

                <label for="modalObsTipoErro" style="display: block; font-weight: 700; font-size: 0.88rem; color: #1e293b; margin-bottom: 6px;">
                    Tipo de Erro / Solicitação <span style="color: #dc2626;">*</span>
                </label>
                <select id="modalObsTipoErro" onchange="aoMudarTipoErroObsSessao()" style="width: 100%; padding: 10px 12px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.9rem; font-weight: 700; color: #0f172a; background: #ffffff; margin-bottom: 12px; outline: none;">
                    <option value="">-- Selecione o tipo de erro --</option>
                    <option value="veiculo">🚌 Erro no Veículo</option>
                    <option value="quantidade">👥 Erro na Quantidade / Ocupação</option>
                    <option value="ambos">🚌👥 Erro no Veículo e na Quantidade</option>
                </select>

                <div id="wrapObsNovoVeiculo" style="display: none; margin-bottom: 12px;">
                    <label for="modalObsNovoVeiculo" style="display: block; font-weight: 700; font-size: 0.85rem; color: #1e3a8a; margin-bottom: 6px;">
                        Escolha o Veículo Correto:
                    </label>
                    <select id="modalObsNovoVeiculo" style="width: 100%; padding: 10px 12px; border: 1.5px solid #93c5fd; border-radius: 10px; font-size: 0.88rem; font-weight: 700; color: #0f172a; background: #ffffff; outline: none;">
                        <option value="">-- Selecione o veículo --</option>
                        <?php foreach ($veiculosDisponiveis as $veicObsOpt): ?>
                            <option value="<?php echo (int)$veicObsOpt['idVeiculo']; ?>" data-prefixo="<?php echo htmlspecialchars(formatarNumeroVeiculo($veicObsOpt['prefixo'])); ?>">
                                🚌 <?php echo htmlspecialchars(formatarNumeroVeiculo($veicObsOpt['prefixo'])); ?><?php echo !empty($veicObsOpt['placa']) ? ' - ' . htmlspecialchars($veicObsOpt['placa']) : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="wrapObsNovaQuantidade" style="display: none; margin-bottom: 12px;">
                    <label id="lblObsNovaQtd" for="modalObsNovaQtdInput" style="display: block; font-weight: 700; font-size: 0.85rem; color: #1e3a8a; margin-bottom: 6px;">
                        Informe a Quantidade / Ocupação Correta:
                    </label>
                    <div id="wrapObsPctButtons" style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px;">
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(0, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">0% (0)</button>
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(13, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">15% (13)</button>
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(30, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">35% (30)</button>
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(42, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">50% (42)</button>
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(54, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">65% (54)</button>
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(82, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">100% (82)</button>
                        <button type="button" class="obs-pct-btn" onclick="cbSelecionarPctObsSessao(100, this)" style="padding:6px 10px;border:1.5px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;font-size:0.78rem;cursor:pointer;">120% (100)</button>
                    </div>
                    <input type="number" id="modalObsNovaQtdInput" min="0" placeholder="Digite a quantidade de passageiros..." style="width: 100%; padding: 10px 12px; border: 1.5px solid #93c5fd; border-radius: 10px; font-size: 0.9rem; font-weight: 700; box-sizing: border-box; outline: none;">
                </div>

                <label for="modalObsTexto" style="display: block; font-weight: 600; font-size: 0.82rem; color: #475569; margin-bottom: 4px;">
                    Detalhe adicional (opcional):
                </label>
                <textarea id="modalObsTexto" rows="2" placeholder="Opcional: adicione um breve motivo..." style="width: 100%; padding: 10px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.86rem; outline: none; box-sizing: border-box; resize: vertical; font-family: inherit;"></textarea>
                <div style="margin-top: 6px; font-size: 0.76rem; color: #64748b;">
                    💡 A solicitação será enviada aos superiores para aceitar ou rejeitar a alteração.
                </div>
            </div>

            <div style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc;">
                <button type="button" onclick="fecharModalObservacaoSessao()" style="padding: 9px 18px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; border-radius: 10px; font-weight: 600; font-size: 0.85rem; cursor: pointer;">
                    Cancelar
                </button>
                <button type="button" id="btnSalvarObsSessao" onclick="salvarObservacaoSessao()" style="padding: 9px 20px; border: none; background: #2563eb; color: #ffffff; border-radius: 10px; font-weight: 700; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(37,99,235,0.25);">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>Salvar Observação</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 2. MODAL DE EDIÇÃO DO DASHBOARD (EXCLUSIVO PARA ADMINISTRADORES) -->
    <div class="modal-overlay" id="modalEdicaoDashboard" style="display: none; align-items: center; justify-content: center; z-index: 99999; padding: 16px; background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px);">
        <div class="modal-card" style="max-width: 520px; width: 100%; border-radius: 16px; background: #ffffff; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.3); overflow: hidden; display: flex; flex-direction: column; border: 1px solid #e2e8f0;">
            <div style="padding: 18px 24px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 38px; height: 38px; border-radius: 10px; background: #eff6ff; color: #2563eb; display: flex; align-items: center; justify-content: center; font-size: 1.2rem;">
                        ✏️
                    </div>
                    <div>
                        <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700; color: #0f172a;" id="modalEditDashTitulo">Editar Registro de Contagem</h3>
                        <span style="font-size: 0.78rem; color: #64748b;" id="modalEditDashSubtitulo">Painel Administrativo — Alteração Controlada</span>
                    </div>
                </div>
                <button type="button" onclick="fecharModalEdicaoDashboard()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>

            <div style="padding: 20px 24px; display: flex; flex-direction: column; gap: 16px; max-height: 75vh; overflow-y: auto;">
                
                <div id="modalEditDashObsBox" style="display: none; background: #fff1f2; border: 1.5px solid #fecdd3; border-left: 5px solid #ef4444; border-radius: 10px; padding: 12px 14px;">
                    <div style="display: flex; align-items: center; gap: 6px; font-weight: 700; color: #9f1239; font-size: 0.84rem; margin-bottom: 4px;">
                        <span>📌 Observação / Solicitação deste registro:</span>
                    </div>
                    <div id="modalEditDashObsTexto" style="color: #881337; font-size: 0.88rem; line-height: 1.45; word-break: break-word;"></div>
                    <div id="modalEditDashAprovarRejeitarBox" style="display: none; margin-top: 12px; padding-top: 10px; border-top: 1px dashed #fda4af;">
                        <div id="modalEditDashPropostaResumo" style="font-size: 0.84rem; font-weight: 700; color: #0f172a; background: #ffffff; border: 1px solid #fecdd3; border-radius: 8px; padding: 8px 10px; margin-bottom: 10px;"></div>
                        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                            <button type="button" onclick="decidirObsRegistroDash('aceitar')" style="flex: 1; background: #16a34a; color: #ffffff; border: none; padding: 9px 14px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer;">
                                ✅ Aceitar Mudança
                            </button>
                            <button type="button" onclick="decidirObsRegistroDash('rejeitar')" style="flex: 1; background: #dc2626; color: #ffffff; border: none; padding: 9px 14px; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer;">
                                ❌ Rejeitar Mudança
                            </button>
                        </div>
                    </div>
                </div>

                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 14px; font-size: 0.82rem; color: #475569; display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                    <div><strong style="color: #1e293b;">Data / Horário:</strong> <span id="modalEditDashInfoDataHora">-</span></div>
                    <div><strong style="color: #1e293b;">Pesquisador:</strong> <span id="modalEditDashInfoPesquisador">-</span></div>
                    <div style="grid-column: span 2;"><strong style="color: #1e293b;">Linha:</strong> <span id="modalEditDashInfoLinha">-</span></div>
                    <div style="grid-column: span 2;"><strong style="color: #1e293b;">Local:</strong> <span id="modalEditDashInfoLocal">-</span></div>
                </div>

                <div id="modalEditDashAdminFields" style="display: flex; flex-direction: column; gap: 16px;">
                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.88rem; color: #1e293b; margin-bottom: 6px;">
                        Ocupação Estimada (%)
                    </label>
                    <select id="modalEditDashOcupSelect" onchange="aoMudarOcupacaoModalEdit(this.value)" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.92rem; font-weight: 700; color: #0f172a; outline: none; background: #ffffff; cursor: pointer; transition: all 0.2s;" onfocus="this.style.borderColor='#2563eb';" onblur="this.style.borderColor='#cbd5e1';">
                        <option value="0" data-pax="0">0% (0 passageiros)</option>
                        <option value="15" data-pax="13">15% (13 passageiros)</option>
                        <option value="35" data-pax="30">35% (30 passageiros)</option>
                        <option value="50" data-pax="42">50% (42 passageiros)</option>
                        <option value="65" data-pax="54">65% (54 passageiros)</option>
                        <option value="100" data-pax="82">100% (82 passageiros)</option>
                        <option value="120" data-pax="100">120% (>100 passageiros)</option>
                    </select>
                    <div style="margin-top: 6px; font-size: 0.82rem; color: #2563eb; font-weight: 700; display: flex; align-items: center; gap: 6px;">
                        <span>Passageiros (atualizado automaticamente):</span>
                        <span id="modalEditDashPaxBadge" style="background: #eff6ff; border: 1px solid #bfdbfe; padding: 2px 8px; border-radius: 6px; font-size: 0.85rem; color: #1d4ed8;">0 pas.</span>
                    </div>
                </div>

                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.88rem; color: #1e293b; margin-bottom: 6px;">
                        Veículo (Prefixo / Placa)
                    </label>
                    <select id="modalEditDashVeiculoSelect" onchange="aoMudarVeiculoModalEdit(this)" style="width: 100%; padding: 10px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.92rem; font-weight: 700; color: #0f172a; outline: none; background: #ffffff; cursor: pointer; transition: all 0.2s;" onfocus="this.style.borderColor='#2563eb';" onblur="this.style.borderColor='#cbd5e1';">
                        <?php foreach ($veiculosDisponiveis as $veicOpt): ?>
                            <option value="<?php echo (int)$veicOpt['idVeiculo']; ?>" 
                                    data-empresa="<?php echo htmlspecialchars(!empty($veicOpt['empresaNome']) ? $veicOpt['empresaNome'] : 'S/ Empresa'); ?>"
                                    data-prefixo="<?php echo htmlspecialchars(formatarNumeroVeiculo($veicOpt['prefixo'])); ?>">
                                🚌 <?php echo htmlspecialchars(formatarNumeroVeiculo($veicOpt['prefixo'])); ?>
                                <?php if (!empty($veicOpt['placa'])): ?> - <?php echo htmlspecialchars($veicOpt['placa']); ?><?php endif; ?>
                                (<?php echo htmlspecialchars(!empty($veicOpt['empresaNome']) ? $veicOpt['empresaNome'] : 'S/ Empresa'); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div style="margin-top: 6px; font-size: 0.82rem; color: #475569; font-weight: 600; display: flex; align-items: center; gap: 6px;">
                        <span>Empresa vinculada:</span>
                        <span id="modalEditDashEmpresaBadge" style="background: #f1f5f9; border: 1px solid #cbd5e1; color: #0f172a; padding: 2px 8px; border-radius: 6px; font-weight: 700;">-</span>
                    </div>
                </div>
                </div>

                <div id="modalEditDashObsEditWrap" style="border-top: 1px dashed #cbd5e1; padding-top: 12px; <?php echo ($isSupervisor && !$isAdmin && !$isGerente) ? '' : 'display: none;'; ?>">
                    <label for="modalEditDashObsInput" style="display: block; font-weight: 700; font-size: 0.88rem; color: #1e293b; margin-bottom: 6px;">
                        Observação do Registro
                    </label>
                    <textarea id="modalEditDashObsInput" rows="3" placeholder="Digite ou edite a observação deste registro..." style="width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.88rem; font-family: inherit; color: #0f172a; outline: none; resize: vertical;"></textarea>
                    <label style="display: inline-flex; align-items: center; gap: 8px; margin-top: 8px; font-size: 0.82rem; font-weight: 600; color: #334155; cursor: pointer;">
                        <input type="checkbox" id="modalEditDashObsResolvida" style="accent-color: #2563eb; width: 16px; height: 16px;">
                        <span>Marcar observação como resolvida</span>
                    </label>
                </div>

            </div>

            <div style="padding: 14px 24px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc;">
                <button type="button" onclick="fecharModalEdicaoDashboard()" style="padding: 10px 18px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; border-radius: 10px; font-weight: 600; font-size: 0.88rem; cursor: pointer;">
                    Cancelar
                </button>
                <button type="button" id="btnSalvarEditDashModal" onclick="solicitarConfirmacaoEdicaoDash()" style="padding: 10px 22px; border: none; background: #2563eb; color: #ffffff; border-radius: 10px; font-weight: 700; font-size: 0.88rem; cursor: pointer; display: flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(37,99,235,0.25);">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>Salvar Alterações</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 3. POP UP DE CONFIRMAÇÃO DA EDIÇÃO DO DASHBOARD -->
    <div class="modal-overlay" id="modalConfirmarEdicaoDash" style="display: none; align-items: center; justify-content: center; z-index: 100000; padding: 16px; background: rgba(15, 23, 42, 0.7); backdrop-filter: blur(4px);">
        <div class="modal-card" style="max-width: 440px; width: 100%; border-radius: 16px; background: #ffffff; box-shadow: 0 30px 60px -15px rgba(0,0,0,0.35); overflow: hidden; padding: 24px; text-align: center; border: 1px solid #e2e8f0;">
            <div style="width: 54px; height: 54px; border-radius: 50%; background: #eff6ff; color: #2563eb; display: inline-flex; align-items: center; justify-content: center; font-size: 1.6rem; margin-bottom: 12px;">
                ⚠️
            </div>
            <h3 style="margin: 0 0 8px 0; font-size: 1.15rem; font-weight: 800; color: #0f172a;">Confirmar Alterações?</h3>
            <p style="margin: 0 0 16px 0; font-size: 0.88rem; color: #64748b; line-height: 1.4;">
                Deseja realmente confirmar a alteração deste registro no banco de dados?
            </p>

            <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px 14px; text-align: left; font-size: 0.85rem; color: #334155; margin-bottom: 20px; display: flex; flex-direction: column; gap: 6px;">
                <div><strong>Ocupação:</strong> <span id="confirmEditOcup" style="color: #2563eb; font-weight: 700;">-</span></div>
                <div><strong>Passageiros:</strong> <span id="confirmEditPax" style="color: #2563eb; font-weight: 700;">-</span></div>
                <div><strong>Veículo:</strong> <span id="confirmEditVeic" style="color: #0f172a; font-weight: 700;">-</span></div>
                <div><strong>Empresa:</strong> <span id="confirmEditEmp" style="color: #0f172a; font-weight: 700;">-</span></div>
            </div>

            <div style="display: flex; gap: 10px; justify-content: center;">
                <button type="button" onclick="fecharModalConfirmarEdicaoDash()" style="flex: 1; padding: 11px 16px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; border-radius: 10px; font-weight: 700; font-size: 0.88rem; cursor: pointer;">
                    Voltar
                </button>
                <button type="button" id="btnConfirmarSalvarEditDash" onclick="executarSalvarEdicaoDash()" style="flex: 1.3; padding: 11px 18px; border: none; background: #2563eb; color: #ffffff; border-radius: 10px; font-weight: 700; font-size: 0.88rem; cursor: pointer; box-shadow: 0 4px 14px rgba(37,99,235,0.3);">
                    Sim, Confirmar
                </button>
            </div>
        </div>
    </div>

    <!-- 4. MODAL DE FILTROS AVANÇADOS DO GRÁFICO -->
    <div class="modal-overlay" id="modalFiltrosAvancadosGrafico" style="display: none; align-items: center; justify-content: center; z-index: 100000; padding: 16px; background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px);">
        <div class="modal-card" style="max-width: 620px; width: 100%; border-radius: 16px; background: #ffffff; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.3); overflow: hidden; display: flex; flex-direction: column; border: 1px solid #e2e8f0; max-height: 90vh;">
            
            <div style="padding: 16px 22px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 38px; height: 38px; border-radius: 10px; background: #eff6ff; color: #2563eb; display: flex; align-items: center; justify-content: center; font-size: 1.2rem;">
                        ⚙️
                    </div>
                    <div>
                        <h3 style="margin: 0; font-size: 1.05rem; font-weight: 800; color: #0f172a;">Filtros Avançados do Gráfico</h3>
                        <span style="font-size: 0.78rem; color: #64748b;">Refine as informações cruzando múltiplos critérios</span>
                    </div>
                </div>
                <button type="button" onclick="fecharModalFiltrosAvancadosGrafico()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>

            <form method="GET" action="index.php" id="form-filtros-avancados-modal" style="display: flex; flex-direction: column; flex: 1; overflow: hidden; margin: 0;">
                <input type="hidden" name="tab" value="historico">
                <input type="hidden" name="visao" value="graficos">
                <input type="hidden" name="grafico_tipo" id="input_modal_grafico_tipo" value="<?php echo htmlspecialchars($graficoTipoAtivo); ?>">

                <div style="padding: 20px 22px; overflow-y: auto; display: flex; flex-direction: column; gap: 16px; max-height: 65vh;">
                    
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px;">
                        <div>
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                            <span>Aplicar Filtros</span>
                        </button>
                    </div>
                </div>

            </form>

        </div>
    </div>

    <!-- JAVASCRIPT EM TEMPO REAL, NAVEGAÇÃO DE ABAS E AJAX -->
    <script>
        // 1. RELÓGIO EM TEMPO REAL E OPÇÃO DE EXIBIR DATA
        let showDateInClock = false;
        
        function toggleDateInClock() {
            showDateInClock = !showDateInClock;
            const btn = document.getElementById('btn-toggle-date');
            if (btn) {
                btn.textContent = showDateInClock ? '📅 Data: ON' : '📅 Data: OFF';
                btn.style.background = showDateInClock ? '#f1f5f9' : '#fee2e2';
                btn.style.color = showDateInClock ? '#334155' : '#991b1b';
                btn.style.borderColor = showDateInClock ? '#cbd5e1' : '#fecaca';
            }
            const btnDrawer = document.getElementById('btn-toggle-date-drawer');
            if (btnDrawer) {
                btnDrawer.textContent = showDateInClock ? '📅 Data: ON' : '📅 Data: OFF';
                btnDrawer.style.background = showDateInClock ? '#f1f5f9' : '#fee2e2';
                btnDrawer.style.color = showDateInClock ? '#334155' : '#991b1b';
                btnDrawer.style.borderColor = showDateInClock ? '#cbd5e1' : '#fecaca';
            }
            updateClock();
        }

        function updateClock() {
            const now = new Date();
            const day = String(now.getDate()).padStart(2, '0');
            const month = String(now.getMonth() + 1).padStart(2, '0');
            const year = now.getFullYear();
            const hours = String(now.getHours()).padStart(2, '0');
            const minutes = String(now.getMinutes()).padStart(2, '0');
            const seconds = String(now.getSeconds()).padStart(2, '0');

            const fullText = showDateInClock
                ? `${day}/${month}/${year} ${hours}:${minutes}:${seconds}`
                : `${hours}:${minutes}:${seconds}`;

            const clockEl = document.getElementById('realtime-clock');
            if (clockEl) {
                clockEl.textContent = fullText;
            }

            const clockDrawerEl = document.getElementById('realtime-clock-drawer');
            if (clockDrawerEl) {
                clockDrawerEl.textContent = fullText;
            }

            const clockMobEl = document.getElementById('realtime-clock-mobile');
            if (clockMobEl) {
                clockMobEl.textContent = showDateInClock ? `${day}/${month} ${hours}:${minutes}` : `${hours}:${minutes}`;
            }

            ['panel-read-date', 'panel-read-date-gerente'].forEach(function(id) {
                const el = document.getElementById(id);
                if (el) el.textContent = `${day}/${month}/${year}`;
            });

            ['panel-read-time', 'panel-read-time-gerente'].forEach(function(id) {
                const el = document.getElementById(id);
                if (el) el.textContent = `${hours}:${minutes}:${seconds}`;
            });
        }
        setInterval(updateClock, 1000);
        updateClock();

        // Variáveis da sessão ativa para chamadas AJAX
        const activeContagemId = <?php echo ($sessaoAtiva ? (int)$sessaoAtiva['idContagem'] : 0); ?>;
        const isModoNaoInformadoSessao = <?php echo ($sessaoAtiva && !empty($isModoNaoInformadoSessao)) ? 'true' : 'false'; ?>;
        const activeTipoContagem = '<?php echo ($sessaoAtiva && !empty($sessaoAtiva['tipoContagem'])) ? strtolower(trim($sessaoAtiva['tipoContagem'])) : 'quantidade'; ?>';
        window.activeTipoTransporte = '<?php echo ($sessaoAtiva && !empty($sessaoAtiva['tipoTransporte'])) ? strtolower(trim($sessaoAtiva['tipoTransporte'])) : ''; ?>';
        let contagemNumeroSelecionado = <?php echo ($sessaoAtiva && !empty($contagemInformadaSessao)) ? 'true' : 'false'; ?>;
        window.frotaVeiculosDisponiveis = <?php echo json_encode(array_values(array_map(function($v) {
            return [
                'idVeiculo' => (int)$v['idVeiculo'],
                'prefixo'   => (string)$v['prefixo'],
                'placa'     => (string)(isset($v['placa']) ? $v['placa'] : '')
            ];
        }, $veiculosDisponiveis))); ?>;
        window.registrosSessaoAtual = <?php echo json_encode(array_values($registrosSessao)); ?>;

        // Salvar progresso da contagem ativa via AJAX (Manter sessão aberta)
        function salvarContagemAtiva() {
            if (!activeContagemId) return;

            // Validação: obriga escolher um número/percentual (inclusive 0) antes de salvar
            if (!contagemNumeroSelecionado) {
                alert('Por favor, selecione um número antes de salvar a contagem.');
                const containerNum = document.querySelector('.percent-btn-grid') || document.querySelector('.counter-btn-grid') || document.querySelector('.counter-display-card');
                if (containerNum) {
                    containerNum.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                return;
            }

            // Validação: caso exista(m) veículo(s) na grade e nenhum esteja marcado como ativo
            const totalVeiculos = document.querySelectorAll('#grid-onibus-registrados .btn-opcao-onibus').length;
            const onibusAtivo = document.querySelector('#grid-onibus-registrados .btn-opcao-onibus.onibus-ativo');
            if (totalVeiculos > 0 && !onibusAtivo) {
                alert('Atenção: Por favor, clique no veículo desejado na lista antes de salvar a contagem.');
                const containerVeic = document.querySelector('.onibus-selection-container') || document.getElementById('grid-onibus-registrados');
                if (containerVeic) {
                    containerVeic.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                return;
            }

            const btns = document.querySelectorAll('.btn-save-action, #btn-salvar-contagem, #btn-salvar-contagem-grid');
            btns.forEach(b => {
                b.disabled = true;
                b.style.opacity = '0.7';
            });

            const formData = new FormData();
            formData.append('action', 'salvar_contagem');
            formData.append('idContagem', activeContagemId);
            const onibusAtivoBtn = document.querySelector('#grid-onibus-registrados .btn-opcao-onibus.onibus-ativo');
            const editVeicInput = document.getElementById('editIdVeiculo');
            const idVeicAtivo = onibusAtivoBtn ? onibusAtivoBtn.getAttribute('data-id-veiculo') : (editVeicInput ? editVeicInput.value : '');
            if (idVeicAtivo) {
                formData.append('idVeiculo', idVeicAtivo);
            }
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                btns.forEach(b => {
                    b.disabled = false;
                    b.style.opacity = '1';
                });
                if (data.success) {
                    showToastNotification(data.message || '✓ Contagem salva com sucesso!');
                    if (data.logs) renderLogs(data.logs);
                    contagemNumeroSelecionado = false;
                    limparPainelNumerosContagem();
                    limparVeiculoAtivoPainel();
                    if (data.limparGrade && Array.isArray(data.veiculos)) {
                        renderGridOnibusSessao(data.veiculos);
                    }
                } else {
                    alert(data.message || 'Por favor, selecione um veículo antes de salvar a contagem.');
                    if (data.missingNumber) {
                        const numSec = document.querySelector('.percent-btn-grid') || document.querySelector('.counter-btn-grid') || document.querySelector('.counter-display-card');
                        if (numSec) {
                            numSec.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                    } else {
                        const busSec = document.querySelector('.onibus-selection-container');
                        if (busSec) {
                            busSec.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                    }
                }
            })
            .catch(err => {
                btns.forEach(b => {
                    b.disabled = false;
                    b.style.opacity = '1';
                });
                console.error('Erro ao salvar contagem:', err);
            });
        }

        // Limpa o painel que mostra os números após salvar a contagem e desmarca todos os botões
        function limparPainelNumerosContagem() {
            const counterEl = document.getElementById('counterTotal');
            const percentEl = document.getElementById('counterTotalPercent');
            const numEl = document.getElementById('counterTotalNum');

            if (counterEl) {
                counterEl.textContent = '—';
                counterEl.classList.add('bounce');
                setTimeout(function() { counterEl.classList.remove('bounce'); }, 200);
            }
            if (percentEl) {
                percentEl.textContent = '%';
                percentEl.classList.add('bounce');
                setTimeout(function() { percentEl.classList.remove('bounce'); }, 200);
            }
            if (numEl) {
                numEl.textContent = '—';
            }

            // Desmarca todos os botões de porcentagem ativos (inclusive 0%)
            document.querySelectorAll('.btn-count-percent').forEach(function(b) {
                b.classList.remove('active-percent');
                b.style.boxShadow = 'none';
                b.style.transform = 'none';
                if (typeof b.blur === 'function') b.blur();
            });

            // Remove seleção/foco residual dos botões numéricos (+1, +5, +10, 0)
            document.querySelectorAll('.btn-count').forEach(function(b) {
                b.classList.remove('active', 'active-percent', 'active-count');
                if (typeof b.blur === 'function') b.blur();
            });
        }

        // Limpa o veículo selecionado após salvar contagem (limpar veículo sempre)
        function limparVeiculoAtivoPainel() {
            const inputBusca = document.getElementById('input-busca-onibus-painel');
            if (inputBusca) inputBusca.value = '';
            const dropdown = document.getElementById('dropdown-sugestoes-onibus-painel');
            if (dropdown) {
                dropdown.style.display = 'none';
                dropdown.innerHTML = '';
            }
            const sessV = document.getElementById('session-veiculo-text');
            if (sessV) sessV.textContent = 'Nenhum ativo';
            const editVeic = document.getElementById('editIdVeiculo');
            if (editVeic) editVeic.value = '';

            // Desmarca qualquer botão de ônibus ativo na grade
            document.querySelectorAll('.btn-opcao-onibus').forEach(btn => {
                btn.classList.remove('onibus-ativo');
                btn.style.border = '2px solid #cbd5e1';
                btn.style.background = '#ffffff';
                const badge = btn.querySelector('.badge-onibus-status');
                if (badge) badge.style.display = 'none';
                const prefSpan = btn.querySelector('span');
                if (prefSpan) prefSpan.style.color = '#0f172a';
            });

            const destaqueBox = document.getElementById('destaque-selecao-ativa');
            const badgeV = document.getElementById('badge-veiculo-ativo-mini');
            if (destaqueBox) {
                destaqueBox.style.background = '#fff7ed';
                destaqueBox.style.borderColor = '#fed7aa';
                const spanLabel = destaqueBox.querySelector('span');
                if (spanLabel) spanLabel.style.color = '#c2410c';
            }
            if (badgeV) {
                badgeV.textContent = 'Nenhum veículo selecionado';
                badgeV.style.color = '#ea580c';
            }
        }

        // Seleção rápida de Ônibus para direcionar a contagem
        function selecionarOnibusContagem(idVeiculo, prefixo) {
            if (!activeContagemId || !idVeiculo) return;

            const btnOpt = document.getElementById('btn-veiculo-opt-' + idVeiculo);
            if (btnOpt) {
                btnOpt.style.opacity = '0.6';
            }

            const formData = new FormData();
            formData.append('action', 'alterar_linha_veiculo');
            formData.append('idContagem', activeContagemId);
            formData.append('idVeiculo', idVeiculo);
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (btnOpt) btnOpt.style.opacity = '1';
                if (data.success) {
                    // Atualiza estados dos botões de ônibus
                    document.querySelectorAll('.btn-opcao-onibus').forEach(btn => {
                        btn.classList.remove('onibus-ativo');
                        btn.style.border = '2px solid #cbd5e1';
                        btn.style.background = '#ffffff';
                        const badge = btn.querySelector('.badge-onibus-status');
                        if (badge) badge.style.display = 'none';
                        const prefSpan = btn.querySelector('span');
                        if (prefSpan) prefSpan.style.color = '#0f172a';
                    });

                    if (btnOpt) {
                        btnOpt.classList.add('onibus-ativo');
                        btnOpt.style.border = '2px solid #2563eb';
                        btnOpt.style.background = '#eff6ff';
                        const badge = btnOpt.querySelector('.badge-onibus-status');
                        if (badge) badge.style.display = 'inline-block';
                        const prefSpan = btnOpt.querySelector('span');
                        if (prefSpan) prefSpan.style.color = '#1d4ed8';
                    }

                    // Atualiza badges e textos na tela
                    const numFmt = formatarNumeroVeiculo(data.veiculoText || prefixo);
                    const badgeV = document.getElementById('badge-veiculo-ativo-mini');
                    if (badgeV) {
                        badgeV.textContent = numFmt;
                        badgeV.style.color = '#15803d';
                    }

                    const destaqueBox = document.getElementById('destaque-selecao-ativa');
                    if (destaqueBox) {
                        destaqueBox.style.background = '#f0fdf4';
                        destaqueBox.style.borderColor = '#bbf7d0';
                        const spanLabel = destaqueBox.querySelector('span');
                        if (spanLabel) spanLabel.style.color = '#166534';
                    }

                    const sessV = document.getElementById('session-veiculo-text');
                    if (sessV) sessV.textContent = numFmt;

                    const editV = document.getElementById('editIdVeiculo');
                    if (editV) editV.value = idVeiculo;

                    showToastNotification('✓ Ônibus ' + numFmt + ' selecionado para a contagem!');
                } else {
                    alert(data.message || 'Erro ao selecionar o veículo.');
                }
            })
            .catch(err => {
                if (btnOpt) btnOpt.style.opacity = '1';
                console.error('Erro ao selecionar ônibus:', err);
            });
        }

        let toastTimeoutId = null;

        function showToastNotification(msg, duration = 2000) {
            let toast = document.getElementById('global-toast-notification');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'global-toast-notification';
                toast.style.cssText = 'position: fixed; bottom: 24px; right: 24px; z-index: 9999; background: #15803d; color: #ffffff; padding: 14px 20px; border-radius: 12px; font-weight: 700; font-size: 0.92rem; box-shadow: 0 10px 25px rgba(0,0,0,0.2); display: flex; align-items: center; gap: 8px; transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1); transform: translateY(100px); opacity: 0;';
                document.body.appendChild(toast);
            }
            if (toastTimeoutId) {
                clearTimeout(toastTimeoutId);
            }
            toast.textContent = msg;
            toast.style.transform = 'translateY(0)';
            toast.style.opacity = '1';

            toastTimeoutId = setTimeout(() => {
                toast.style.transform = 'translateY(100px)';
                toast.style.opacity = '0';
            }, duration);
        }

        // 2. ALTERNÂNCIA DE ABAS DO USUÁRIO (Contador vs Meu Histórico) + MENU MOBILE
        function switchUserTab(tabId, btn) {
            const tabs = document.querySelectorAll('.user-tab-content');
            tabs.forEach(t => t.style.display = 'none');

            const target = document.getElementById('user-' + tabId);
            if (target) target.style.display = 'block';

            const btns = document.querySelectorAll('.tabs-navigation .tab-btn');
            btns.forEach(b => b.classList.remove('active'));
            if (btn) btn.classList.add('active');

            // Sincroniza itens do menu hamburguer e barra inferior mobile
            const tabLabels = {
                'tab-contador': 'Painel de Contagem',
                'tab-historico': 'Dashboard'
            };
            const pillName = document.getElementById('cb-mobile-current-tab-name');
            if (pillName && tabLabels[tabId]) {
                pillName.textContent = tabLabels[tabId];
            }

            document.querySelectorAll('.cb-drawer-nav-item[data-tab-target]').forEach(item => {
                item.classList.toggle('active', item.getAttribute('data-tab-target') === tabId);
            });

            document.querySelectorAll('.cb-bottom-nav-btn[data-tab-target]').forEach(item => {
                item.classList.toggle('active', item.getAttribute('data-tab-target') === tabId);
            });

            closeMobileDrawer();

            if (tabId === 'tab-contador') {
                if (typeof limparTodasSelecoesObrigatorias === 'function') {
                    limparTodasSelecoesObrigatorias();
                }
                const selPesq = document.getElementById('select_idPesquisa');
                if (selPesq && typeof aoMudarPesquisaSelecionada === 'function') {
                    if (selPesq.options.length === 1 && selPesq.value) {
                        aoMudarPesquisaSelecionada(selPesq.value);
                    } else if (selPesq.options.length > 1) {
                        selPesq.selectedIndex = 0;
                        aoMudarPesquisaSelecionada('');
                    }
                }
            }
        }

        // Funções de Controle do Menu Hamburguer e Componentes Práticos Mobile
        function toggleMobileDrawer() {
            const drawer = document.getElementById('cb-mobile-drawer');
            const backdrop = document.getElementById('cb-mobile-backdrop');
            const trigger = document.getElementById('cb-hamburger-trigger');
            if (!drawer || !backdrop) return;
            const isOpen = drawer.classList.toggle('open');
            backdrop.classList.toggle('open', isOpen);
            if (trigger) trigger.classList.toggle('is-active', isOpen);
            document.body.style.overflow = isOpen ? 'hidden' : '';
        }

        function closeMobileDrawer() {
            const drawer = document.getElementById('cb-mobile-drawer');
            const backdrop = document.getElementById('cb-mobile-backdrop');
            const trigger = document.getElementById('cb-hamburger-trigger');
            if (drawer) drawer.classList.remove('open');
            if (backdrop) backdrop.classList.remove('open');
            if (trigger) trigger.classList.remove('is-active');
            document.body.style.overflow = '';
        }

        function toggleMobileDadosCard(sufixo) {
            const suffix = sufixo ? ('-' + sufixo) : '';
            const col = document.getElementById('cb-dados-card-col' + suffix);
            const arrow = document.getElementById('cb-mobile-dados-arrow' + suffix);
            if (!col) return;
            const isCollapsed = col.classList.toggle('cb-mobile-collapsed');
            if (arrow) arrow.textContent = isCollapsed ? '▾' : '▴';
        }

        function syncMobileTurnoSelect(val, sufixo) {
            const suffix = sufixo ? ('_' + sufixo) : '';
            const selTurnoInit = document.getElementById('select_iniciar_turno' + suffix);
            if (selTurnoInit && selTurnoInit.value !== val) {
                selTurnoInit.value = val;
            }
            const selTurnoMobile = document.getElementById('select_iniciar_turno_mobile' + suffix);
            if (selTurnoMobile && selTurnoMobile.value !== val) {
                selTurnoMobile.value = val;
            }
        }

        function toggleMobileSessionInfo() {
            const grid = document.getElementById('cb-session-info-grid');
            const btn = document.getElementById('cb-btn-toggle-session-info');
            const txt = document.getElementById('cb-session-info-btn-text');
            if (!grid) return;
            const isCollapsed = grid.classList.toggle('cb-mobile-collapsed');
            if (btn) btn.classList.toggle('is-expanded', !isCollapsed);
            if (txt) txt.textContent = isCollapsed ? 'Info da Linha ▾' : 'Ocultar Info ▴';
        }

        function openAlterarLinhaVeiculoModal() {
            const modal = document.getElementById('alterarLinhaVeiculoModal');
            if (modal) {
                modal.classList.add('active');
                modal.style.setProperty('display', 'flex', 'important');
            }
        }

        function closeAlterarLinhaVeiculoModal() {
            const modal = document.getElementById('alterarLinhaVeiculoModal');
            if (modal) {
                modal.classList.remove('active');
                modal.style.display = 'none';
            }
        }

        function toggleMobileSessionMenu(e) {
            if (e) e.stopPropagation();
            const menu = document.getElementById('cb-mobile-session-dropdown');
            if (menu) menu.classList.toggle('open');
        }

        function closeMobileSessionMenu() {
            const menu = document.getElementById('cb-mobile-session-dropdown');
            if (menu) menu.classList.remove('open');
        }

        function toggleMobileDashFilters() {
            const form = document.getElementById('form-filtros-historico');
            const lbl = document.getElementById('cb-mobile-filter-toggle-label');
            if (!form) return;
            const isCollapsed = form.classList.toggle('cb-mobile-collapsed');
            if (lbl) lbl.textContent = isCollapsed ? 'Mostrar Filtros ▾' : 'Ocultar Filtros ▴';
        }

        document.addEventListener('click', function(e) {
            const menu = document.getElementById('cb-mobile-session-dropdown');
            if (menu && menu.classList.contains('open') && !e.target.closest('.cb-mobile-session-bar')) {
                menu.classList.remove('open');
            }
        });

        // 3. PAGINAÇÃO, FILTRO DE BUSCA E DESTAQUE (HIGHLIGHT) NA TABELA DE HISTÓRICO
        let historyCurrentPage = 1;
        let historyPageSize = 10;

        function getHistoryTableRows() {
            const tbody = document.querySelector('#userHistoryTable tbody');
            if (!tbody) return [];
            const allRows = Array.from(tbody.querySelectorAll('tr'));
            return allRows.filter(row => row.cells.length > 1 && row.id !== 'userHistoryNoDataRow');
        }

        function filterUserHistoryTable(query) {
            historyCurrentPage = 1;
            renderHistoryPage(query);
        }

        function changeHistoryPageSize(newSize) {
            historyPageSize = parseInt(newSize) || 10;
            historyCurrentPage = 1;
            renderHistoryPage();
        }

        function goToHistoryPage(page) {
            historyCurrentPage = page;
            renderHistoryPage();
            const tableCard = document.querySelector('#userHistoryTable');
            if (tableCard) {
                tableCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        }

        function renderHistoryPage(query) {
            if (query === undefined) {
                const searchInput = document.getElementById('search-history-input');
                query = searchInput ? searchInput.value : '';
            }
            const rawQuery = query ? query.trim() : '';
            const qLower = rawQuery.toLowerCase();

            const rows = getHistoryTableRows();
            const noDataRow = document.getElementById('userHistoryNoDataRow');

            // 1. Filtrar linhas que coincidem com a busca
            const matchingRows = [];
            rows.forEach(row => {
                const rowText = row.textContent.toLowerCase();
                const matches = (qLower === '' || rowText.indexOf(qLower) !== -1);
                if (matches) {
                    matchingRows.push(row);
                } else {
                    row.style.display = 'none';
                }
            });

            const totalMatching = matchingRows.length;
            const totalPages = Math.max(1, Math.ceil(totalMatching / historyPageSize));

            if (historyCurrentPage > totalPages) historyCurrentPage = totalPages;
            if (historyCurrentPage < 1) historyCurrentPage = 1;

            const startIndex = (historyCurrentPage - 1) * historyPageSize;
            const endIndex = Math.min(startIndex + historyPageSize, totalMatching);

            // 2. Exibir apenas a página atual das linhas filtradas
            matchingRows.forEach((row, index) => {
                if (index >= startIndex && index < endIndex) {
                    row.style.display = '';
                    for (let i = 0; i < row.cells.length - 1; i++) {
                        highlightTextInElement(row.cells[i], rawQuery);
                    }
                } else {
                    row.style.display = 'none';
                }
            });

            // 3. Atualizar texto informativo
            const infoEl = document.getElementById('historyPaginationInfo');
            if (infoEl) {
                if (totalMatching === 0) {
                    infoEl.textContent = 'Nenhuma contagem localizada';
                } else {
                    infoEl.textContent = `Mostrando ${startIndex + 1} a ${endIndex} de ${totalMatching} contagens`;
                }
            }

            // 4. Exibir/Ocultar linha de mensagem de resultado vazio
            if (noDataRow) {
                if (totalMatching === 0) {
                    noDataRow.style.display = '';
                } else {
                    noDataRow.style.display = 'none';
                }
            }

            // 5. Renderizar botões de paginação
            const buttonsContainer = document.getElementById('historyPaginationButtons');
            if (!buttonsContainer) return;

            if (totalMatching <= historyPageSize && totalPages <= 1) {
                buttonsContainer.innerHTML = '';
                return;
            }

            let buttonsHtml = '';

            // Botão Anterior
            const prevDisabled = (historyCurrentPage <= 1) ? 'disabled' : '';
            buttonsHtml += `<button type="button" class="pg-btn pg-nav" ${prevDisabled} onclick="goToHistoryPage(${historyCurrentPage - 1})" title="Página Anterior">&lsaquo; Anterior</button>`;

            // Lógica de numeração de páginas
            const maxVisiblePages = 5;
            let startPage = Math.max(1, historyCurrentPage - 2);
            let endPage = Math.min(totalPages, startPage + maxVisiblePages - 1);

            if (endPage - startPage + 1 < maxVisiblePages) {
                startPage = Math.max(1, endPage - maxVisiblePages + 1);
            }

            if (startPage > 1) {
                buttonsHtml += `<button type="button" class="pg-btn" onclick="goToHistoryPage(1)">1</button>`;
                if (startPage > 2) {
                    buttonsHtml += `<span class="pg-ellipsis">&hellip;</span>`;
                }
            }

            for (let p = startPage; p <= endPage; p++) {
                const activeClass = (p === historyCurrentPage) ? 'active' : '';
                buttonsHtml += `<button type="button" class="pg-btn ${activeClass}" onclick="goToHistoryPage(${p})">${p}</button>`;
            }

            if (endPage < totalPages) {
                if (endPage < totalPages - 1) {
                    buttonsHtml += `<span class="pg-ellipsis">&hellip;</span>`;
                }
                buttonsHtml += `<button type="button" class="pg-btn" onclick="goToHistoryPage(${totalPages})">${totalPages}</button>`;
            }

            // Botão Próxima
            const nextDisabled = (historyCurrentPage >= totalPages) ? 'disabled' : '';
            buttonsHtml += `<button type="button" class="pg-btn pg-nav" ${nextDisabled} onclick="goToHistoryPage(${historyCurrentPage + 1})" title="Próxima Página">Próxima &rsaquo;</button>`;

            buttonsContainer.innerHTML = buttonsHtml;
        }

        function highlightTextInElement(element, query) {
            if (!element.dataset.origHtml) {
                element.dataset.origHtml = element.innerHTML;
            }
            const orig = element.dataset.origHtml;
            if (!query) {
                element.innerHTML = orig;
                return;
            }

            const escapedQuery = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp(`(${escapedQuery})`, 'gi');

            const parts = orig.split(/(<[^>]+>)/g);
            const highlightedParts = parts.map(part => {
                if (part.startsWith('<') && part.endsWith('>')) {
                    return part;
                }
                return part.replace(regex, '<mark class="search-highlight">$1</mark>');
            });

            element.innerHTML = highlightedParts.join('');
        }

        // Helper para cálculo do rótulo percentual
        function getPercentualLabel(total, capacidade) {
            const t = parseInt(total) || 0;
            const cap = parseInt(capacidade) || 0;
            if (cap > 0) return Math.round((t / cap) * 100) + '%';
            if (t >= 100) return '120%';
            if (t >= 82) return '100%';
            if (t >= 54) return '65%';
            if (t >= 42) return '50%';
            if (t >= 30) return '35%';
            if (t >= 13) return '15%';
            return '0%';
        }

        function getPaxPorOcupacao(ocup) {
            const num = parseInt(ocup, 10) || 0;
            if (num >= 120) return 100;
            if (num >= 100) return 82;
            if (num >= 65) return 54;
            if (num >= 50) return 42;
            if (num >= 35) return 30;
            if (num >= 15) return 13;
            return 0;
        }

        // --- CONTROLE DO MODAL DE OBSERVAÇÃO DA SESSÃO (ESTRUTURADA) ---
        function aoMudarTipoErroObsSessao() {
            const tipoSel = document.getElementById('modalObsTipoErro');
            const wrapVeic = document.getElementById('wrapObsNovoVeiculo');
            const wrapQtd = document.getElementById('wrapObsNovaQuantidade');
            const tipo = tipoSel ? tipoSel.value : '';
            if (wrapVeic) wrapVeic.style.display = (tipo === 'veiculo' || tipo === 'ambos') ? 'block' : 'none';
            if (wrapQtd) wrapQtd.style.display = (tipo === 'quantidade' || tipo === 'ambos') ? 'block' : 'none';
        }

        window.cbActiveSessionTipoTransporte = <?php echo json_encode($sessaoAtiva['tipoTransporte'] ?? ''); ?>;
        window.cbActiveSessionTipoContagem = <?php echo json_encode($sessaoAtiva['tipoContagem'] ?? ''); ?>;
        window.cbActiveSessionIdLinha = <?php echo json_encode($sessaoAtiva['idLinha'] ?? ''); ?>;
        window.cbActiveSessionIdLocal = <?php echo json_encode($sessaoAtiva['idLocal'] ?? ''); ?>;
        function cbSelecionarPctObsSessao(qtd, btnEl) {
            const inp = document.getElementById('modalObsNovaQtdInput');
            if (inp) inp.value = qtd;
            document.querySelectorAll('#wrapObsPctButtons .obs-pct-btn').forEach(b => {
                b.style.background = '#f8fafc'; b.style.borderColor = '#cbd5e1'; b.style.color = '#0f172a';
            });
            if (btnEl) {
                btnEl.style.background = '#faf5ff'; btnEl.style.borderColor = '#7e22ce'; btnEl.style.color = '#6b21a8';
            }
        }
        function abrirModalObservacaoSessao(target, obs, hora, veiculo) {
            let idContagem = '';
            let observacao = '';
            let horaVal = '';
            let veiculoVal = '';

            if (target && typeof target === 'object' && typeof target.getAttribute === 'function') {
                const btn = (target.closest && typeof target.closest === 'function') ? (target.closest('.btn-obs-sessao') || target) : target;
                idContagem = btn.getAttribute('data-id') || btn.getAttribute('data-id-contagem') || '';
                observacao = btn.getAttribute('data-obs') || '';
                horaVal = btn.getAttribute('data-hora') || '';
                veiculoVal = btn.getAttribute('data-veiculo') || '';
            } else {
                idContagem = target || '';
                observacao = obs || '';
                horaVal = hora || '';
                veiculoVal = veiculo || '';
            }

            const modal = document.getElementById('modalObservacaoSessao');
            if (!modal) return;
            document.getElementById('modalObsIdContagem').value = idContagem || '';
            const tipoEl = document.getElementById('modalObsTipoErro');
            const veicEl = document.getElementById('modalObsNovoVeiculo');
            const qtdEl  = document.getElementById('modalObsNovaQtdInput');
            if (tipoEl) tipoEl.value = '';
            if (veicEl) {
                veicEl.value = '';
                const btnSrc = (target && typeof target === 'object' && typeof target.getAttribute === 'function') ? ((target.closest && target.closest('.btn-obs-sessao')) || target) : null;
                const tpObs = ((btnSrc && btnSrc.getAttribute('data-tipo-transporte')) || window.cbActiveSessionTipoTransporte || '').trim().toLowerCase();
                Array.from(veicEl.options).forEach(opt => {
                    if (!opt.value) { opt.hidden = false; opt.disabled = false; opt.style.display = ''; return; }
                    const dig = String(opt.getAttribute('data-prefixo') || opt.textContent || '').replace(/\D/g, '');
                    let ok = true;
                    if (tpObs === 'stco') ok = dig.length > 0 && (dig[0] === '2' || dig[0] === '3');
                    else if (tpObs === 'brt') ok = dig.length > 0 && dig[0] === '4';
                    opt.hidden = !ok;
                    opt.disabled = !ok;
                    opt.style.display = ok ? '' : 'none';
                });
            }
            if (qtdEl)  qtdEl.value  = '';
            document.querySelectorAll('#wrapObsPctButtons .obs-pct-btn').forEach(b => {
                b.style.background = '#f8fafc'; b.style.borderColor = '#cbd5e1'; b.style.color = '#0f172a';
            });
            const btnSrcQtd = (target && typeof target === 'object' && typeof target.getAttribute === 'function') ? ((target.closest && target.closest('.btn-obs-sessao')) || target) : null;
            const tcObs = ((btnSrcQtd && btnSrcQtd.getAttribute('data-tipo-contagem')) || window.cbActiveSessionTipoContagem || '').trim().toLowerCase();
            const isPercObs = tcObs.indexOf('perc') !== -1;
            const wrapPctBtns = document.getElementById('wrapObsPctButtons');
            const lblQtdObs = document.getElementById('lblObsNovaQtd');
            if (wrapPctBtns) wrapPctBtns.style.display = isPercObs ? 'flex' : 'none';
            if (qtdEl) qtdEl.style.display = isPercObs ? 'none' : 'block';
            if (lblQtdObs) lblQtdObs.textContent = isPercObs ? 'Selecione a Ocupação (%) Correta:' : 'Informe a Quantidade Correta (Passageiros):';
            aoMudarTipoErroObsSessao();
            document.getElementById('modalObsTexto').value = '';
            document.getElementById('modalObsInfoHora').textContent = horaVal || '-';
            document.getElementById('modalObsInfoVeiculo').textContent = veiculoVal || '-';
            document.getElementById('modalObsSessaoTitulo').textContent = 'Solicitar Correção — Registro #' + idContagem;
            modal.classList.add('active');
            modal.style.display = 'flex';
        }

        function fecharModalObservacaoSessao() {
            const modal = document.getElementById('modalObservacaoSessao');
            if (modal) {
                modal.classList.remove('active');
                modal.style.display = 'none';
            }
        }

        function salvarObservacaoSessao() {
            const idContagem = parseInt(document.getElementById('modalObsIdContagem').value, 10);
            const tipoErro   = (document.getElementById('modalObsTipoErro').value || '').trim();
            const novoIdVeic = document.getElementById('modalObsNovoVeiculo') ? document.getElementById('modalObsNovoVeiculo').value : '';
            const novaQtd    = document.getElementById('modalObsNovaQtdInput') ? document.getElementById('modalObsNovaQtdInput').value : '';
            const obsTexto   = (document.getElementById('modalObsTexto').value || '').trim();
            const btn = document.getElementById('btnSalvarObsSessao');

            if (!idContagem) {
                alert('ID de registro inválido.');
                return;
            }
            if (!tipoErro) {
                alert('Selecione o tipo de erro (Veículo, Quantidade ou Ambos).');
                return;
            }
            if ((tipoErro === 'veiculo' || tipoErro === 'ambos') && !novoIdVeic) {
                alert('Selecione o veículo correto.');
                return;
            }
            if ((tipoErro === 'quantidade' || tipoErro === 'ambos') && (novaQtd === '' || parseInt(novaQtd, 10) < 0)) {
                alert('Informe a quantidade/ocupação correta.');
                return;
            }

            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span>Salvando...</span>';
            }

            const formData = new FormData();
            formData.append('action', 'salvar_observacao_sessao');
            formData.append('idContagem', idContagem);
            formData.append('tipoErro', tipoErro);
            formData.append('novoIdVeiculo', novoIdVeic);
            formData.append('novaQuantidade', novaQtd);
            formData.append('observacao', obsTexto);
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = `<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg><span>Salvar Observação</span>`;
                }
                if (data.success) {
                    fecharModalObservacaoSessao();
                    const obsFinal = data.observacao || obsTexto;
                    if (window.registrosSessaoAtual && Array.isArray(window.registrosSessaoAtual)) {
                        const target = window.registrosSessaoAtual.find(r => (parseInt(r.idRegistro || r.idContagem, 10) === idContagem));
                        if (target) target.observacao = obsFinal;
                    }
                    ['row-log-sessao-' + idContagem, 'row-expand-sessao-' + idContagem].forEach(rowId => {
                        const row = document.getElementById(rowId);
                        if (row) {
                            const btnObs = row.querySelector('.btn-obs-sessao');
                            if (btnObs) {
                                btnObs.setAttribute('data-obs', obsFinal);
                                if (obsFinal !== '') {
                                    btnObs.classList.add('has-obs');
                                    btnObs.style.background = '#eff6ff';
                                    btnObs.style.color = '#1d4ed8';
                                    btnObs.style.borderColor = '#93c5fd';
                                    btnObs.title = 'Observação: ' + obsFinal;
                                    const sp = btnObs.querySelector('span');
                                    if (sp) sp.textContent = 'Obs Salva ✎';
                                } else {
                                    btnObs.classList.remove('has-obs');
                                    btnObs.style.background = '#f8fafc';
                                    btnObs.style.color = '#475569';
                                    btnObs.style.borderColor = '#cbd5e1';
                                    btnObs.title = 'Adicionar observação a este registro';
                                    const sp = btnObs.querySelector('span');
                                    if (sp) sp.textContent = 'Observação';
                                }
                            }
                        }
                    });
                } else {
                    alert(data.message || 'Erro ao salvar observação.');
                }
            })
            .catch(err => {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = `<span>Salvar Observação</span>`;
                }
                alert('Erro de comunicação ao salvar a observação.');
            });
        }

        // --- CONTROLE DO MODAL DE EDIÇÃO DO DASHBOARD (ADMIN COMPLETO / SUPERVISOR OBSERVAÇÕES) ---
        const isSupervisorOnlyEdit = <?php echo ($isSupervisor && !$isAdmin && !$isGerente) ? 'true' : 'false'; ?>;
        let btnEditDashAlvo = null;
        let editDashDadosAtuais = {};

        function abrirModalEdicaoDashboard(btnEl) {
            if (!btnEl) return;
            const btn = (btnEl.closest && typeof btnEl.closest === 'function') ? (btnEl.closest('.btn-edit-dash-row') || btnEl) : btnEl;
            btnEditDashAlvo = btn;
            const modal = document.getElementById('modalEdicaoDashboard');
            if (!modal) return;

            const idContagem = btn.getAttribute('data-id-contagem') || '0';
            const idPesquisa = btn.getAttribute('data-id-pesquisa') || '0';
            const idVp = btn.getAttribute('data-id-vp') || '0';
            const idVeic = btn.getAttribute('data-id-veiculo') || '';
            const prefixo = btn.getAttribute('data-prefixo') || '';
            const empresa = btn.getAttribute('data-empresa') || '';
            const pax = btn.getAttribute('data-pax') || '0';
            const ocup = btn.getAttribute('data-ocup') || '0';
            const obs = btn.getAttribute('data-obs') || '';
            const datahora = btn.getAttribute('data-datahora') || '-';
            const linha = btn.getAttribute('data-linha') || '-';
            const local = btn.getAttribute('data-local') || '-';
            const pesq = btn.getAttribute('data-pesquisador') || '-';

            editDashDadosAtuais = {
                idContagem: parseInt(idContagem, 10) || 0,
                idPesquisa: parseInt(idPesquisa, 10) || 0,
                idVeiculoPesquisado: parseInt(idVp, 10) || 0,
                idVeiculoOriginal: idVeic,
                prefixoOriginal: prefixo,
                empresaOriginal: empresa,
                paxOriginal: parseInt(pax, 10) || 0,
                ocupOriginal: parseInt(ocup, 10) || 0,
                obs: obs
            };

            const idExibir = idContagem !== '0' ? idContagem : idPesquisa;
            document.getElementById('modalEditDashTitulo').textContent = isSupervisorOnlyEdit ? ('Editar Observação #' + idExibir) : ('Editar Contagem #' + idExibir);
            const subEl = document.getElementById('modalEditDashSubtitulo');
            if (subEl) subEl.textContent = isSupervisorOnlyEdit ? 'Painel do Supervisor — Edição de Observações' : 'Painel Administrativo — Alteração Controlada';
            const adminFieldsEl = document.getElementById('modalEditDashAdminFields');
            if (adminFieldsEl) adminFieldsEl.style.display = isSupervisorOnlyEdit ? 'none' : 'flex';
            const obsEditWrap = document.getElementById('modalEditDashObsEditWrap');
            if (obsEditWrap) obsEditWrap.style.display = isSupervisorOnlyEdit ? 'block' : 'none';
            const obsInputEl = document.getElementById('modalEditDashObsInput');
            if (obsInputEl) obsInputEl.value = obs || '';
            const obsResChk = document.getElementById('modalEditDashObsResolvida');
            if (obsResChk) obsResChk.checked = false;
            document.getElementById('modalEditDashInfoDataHora').textContent = datahora;
            document.getElementById('modalEditDashInfoPesquisador').textContent = pesq;
            document.getElementById('modalEditDashInfoLinha').textContent = linha;
            document.getElementById('modalEditDashInfoLocal').textContent = local;

            const obsBox = document.getElementById('modalEditDashObsBox');
            const obsTxtEl = document.getElementById('modalEditDashObsTexto');
            const aprovarRejBox = document.getElementById('modalEditDashAprovarRejeitarBox');
            const propostaResumo = document.getElementById('modalEditDashPropostaResumo');
            const btnSalvarModal = document.getElementById('btnSalvarEditDashModal');

            const obsTipoErro = btn.getAttribute('data-obs-tipo-erro') || '';
            const obsNovoVeicPref = btn.getAttribute('data-obs-novo-veiculo-prefixo') || '';
            const obsNovaQtd = btn.getAttribute('data-obs-nova-qtd') || '';
            const obsStatus = btn.getAttribute('data-obs-status') || '';
            const temPropostaPendente = (obsStatus === 'pendente' && obsTipoErro !== '');

            if (obs && obs.trim() !== '') {
                obsTxtEl.textContent = obs;
                obsBox.style.display = 'block';
            } else {
                obsBox.style.display = 'none';
            }

            if (aprovarRejBox && propostaResumo) {
                if (temPropostaPendente) {
                    let partes = [];
                    if (obsTipoErro === 'veiculo' || obsTipoErro === 'ambos') {
                        partes.push('🚌 Novo Veículo: ' + (obsNovoVeicPref || '-'));
                    }
                    if (obsTipoErro === 'quantidade' || obsTipoErro === 'ambos') {
                        partes.push('👥 Nova Quantidade: ' + (obsNovaQtd !== '' ? obsNovaQtd : '0'));
                    }
                    propostaResumo.textContent = partes.join('   |   ');
                    aprovarRejBox.style.display = 'block';
                    if (adminFieldsEl) adminFieldsEl.style.display = 'none';
                    if (obsEditWrap) obsEditWrap.style.display = 'none';
                    if (btnSalvarModal) btnSalvarModal.style.display = 'none';
                } else {
                    aprovarRejBox.style.display = 'none';
                    if (btnSalvarModal) btnSalvarModal.style.display = 'flex';
                }
            }

            const ocupSelect = document.getElementById('modalEditDashOcupSelect');
            if (ocupSelect) {
                let matchedVal = '0';
                const parsedOcup = parseInt(ocup, 10) || 0;
                const options = Array.from(ocupSelect.options);
                for (let opt of options) {
                    if (parseInt(opt.value, 10) === parsedOcup) {
                        matchedVal = opt.value;
                        break;
                    }
                }
                ocupSelect.value = matchedVal;
                aoMudarOcupacaoModalEdit(matchedVal);
            }

            const veicSelect = document.getElementById('modalEditDashVeiculoSelect');
            if (veicSelect) {
                if (idVeic) {
                    veicSelect.value = idVeic;
                }
                aoMudarVeiculoModalEdit(veicSelect);
            }

            modal.classList.add('active');
            modal.style.display = 'flex';
        }

        function fecharModalEdicaoDashboard() {
            const modal = document.getElementById('modalEdicaoDashboard');
            if (modal) {
                modal.classList.remove('active');
                modal.style.display = 'none';
            }
        }

        function aoMudarOcupacaoModalEdit(val) {
            const paxCalculado = getPaxPorOcupacao(val);
            const badge = document.getElementById('modalEditDashPaxBadge');
            if (badge) {
                badge.textContent = paxCalculado + ' pas.';
            }
        }

        function aoMudarVeiculoModalEdit(selectEl) {
            const badge = document.getElementById('modalEditDashEmpresaBadge');
            if (!badge || !selectEl) return;
            const opt = selectEl.options[selectEl.selectedIndex];
            if (opt) {
                const empNome = opt.getAttribute('data-empresa') || 'S/ Empresa';
                badge.textContent = empNome;
            } else {
                badge.textContent = '-';
            }
        }

        function solicitarConfirmacaoEdicaoDash() {
            if (isSupervisorOnlyEdit) {
                executarSalvarEdicaoDash();
                return;
            }
            const ocupSelect = document.getElementById('modalEditDashOcupSelect');
            const veicSelect = document.getElementById('modalEditDashVeiculoSelect');
            if (!ocupSelect || !veicSelect) return;

            const novaOcup = ocupSelect.value;
            const novosPax = getPaxPorOcupacao(novaOcup);

            const optVeic = veicSelect.options[veicSelect.selectedIndex];
            const novoPrefixo = optVeic ? (optVeic.getAttribute('data-prefixo') || optVeic.textContent.trim()) : '-';
            const novaEmpresa = optVeic ? (optVeic.getAttribute('data-empresa') || 'S/ Empresa') : '-';

            document.getElementById('confirmEditOcup').textContent = novaOcup + '%';
            document.getElementById('confirmEditPax').textContent = novosPax + ' passageiros';
            document.getElementById('confirmEditVeic').textContent = '🚌 ' + novoPrefixo;
            document.getElementById('confirmEditEmp').textContent = novaEmpresa;

            const popModal = document.getElementById('modalConfirmarEdicaoDash');
            if (popModal) {
                popModal.classList.add('active');
                popModal.style.display = 'flex';
            }
        }

        function fecharModalConfirmarEdicaoDash() {
            const popModal = document.getElementById('modalConfirmarEdicaoDash');
            if (popModal) {
                popModal.classList.remove('active');
                popModal.style.display = 'none';
            }
        }

        function executarSalvarEdicaoDash() {
            const ocupSelect = document.getElementById('modalEditDashOcupSelect');
            const veicSelect = document.getElementById('modalEditDashVeiculoSelect');
            const btnConfirm = document.getElementById('btnConfirmarSalvarEditDash');

            const novaOcup = parseInt(ocupSelect.value, 10) || 0;
            const novosPax = getPaxPorOcupacao(novaOcup);
            const novoIdVeiculo = parseInt(veicSelect.value, 10) || 0;

            if (btnConfirm) {
                btnConfirm.disabled = true;
                btnConfirm.textContent = 'Salvando...';
            }

            const formData = new FormData();
            formData.append('action', 'admin_editar_registro_dashboard');
            formData.append('idContagem', editDashDadosAtuais.idContagem || 0);
            formData.append('idPesquisa', editDashDadosAtuais.idPesquisa || 0);
            formData.append('idVeiculoPesquisado', editDashDadosAtuais.idVeiculoPesquisado || 0);
            formData.append('ocupacao', novaOcup);
            formData.append('passageiros', novosPax);
            formData.append('idVeiculo', novoIdVeiculo);
            if (isSupervisorOnlyEdit) {
                const obsInp = document.getElementById('modalEditDashObsInput');
                const obsRes = document.getElementById('modalEditDashObsResolvida');
                formData.append('observacao', obsInp ? obsInp.value : '');
                formData.append('observacao_resolvida', (obsRes && obsRes.checked) ? '1' : '0');
            }
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (btnConfirm) {
                    btnConfirm.disabled = false;
                    btnConfirm.textContent = 'Sim, Confirmar';
                }

                if (data.success) {
                    fecharModalConfirmarEdicaoDash();
                    fecharModalEdicaoDashboard();

                    if (data.supervisorOnlyObs && btnEditDashAlvo) {
                        btnEditDashAlvo.setAttribute('data-obs', data.novaObservacao || '');
                        const wrap = btnEditDashAlvo.parentElement;
                        if (wrap) {
                            let dot = wrap.querySelector('.badge-dot-obs');
                            const precisaDot = (data.novaObservacao && data.novaObservacao.trim() !== '' && !data.observacaoResolvida);
                            if (precisaDot) {
                                if (!dot) {
                                    dot = document.createElement('span');
                                    dot.className = 'badge-dot-obs';
                                    dot.style.cssText = 'position: absolute; top: -5px; right: -5px; width: 11px; height: 11px; background-color: #ef4444; border: 2px solid #ffffff; border-radius: 50%; pointer-events: none; z-index: 2;';
                                    wrap.appendChild(dot);
                                }
                                dot.title = 'Observação: ' + data.novaObservacao;
                            } else if (dot) {
                                dot.remove();
                            }
                        }
                        return;
                    }

                    if (btnEditDashAlvo) {
                        const tr = btnEditDashAlvo.closest('tr');
                        if (tr) {
                            const celOcup = tr.querySelector('.col-metric-ocup-cell');
                            if (celOcup) {
                                celOcup.textContent = data.novaOcupacao + '%';
                                celOcup.setAttribute('data-ocup', data.novaOcupacao + '%');
                                celOcup.setAttribute('data-media', data.novaOcupacao + '%');
                            }
                            const celPax = tr.querySelector('.cell-dash-pax');
                            if (celPax) {
                                celPax.textContent = Number(data.novosPassageiros).toLocaleString('pt-BR');
                            }
                            const celVeic = tr.querySelector('.cell-dash-veiculo');
                            if (celVeic && data.novoPrefixo) {
                                celVeic.textContent = data.novoPrefixo;
                            }
                            const celEmp = tr.querySelector('.cell-dash-empresa');
                            if (celEmp && data.novaEmpresa) {
                                celEmp.textContent = data.novaEmpresa;
                            }

                            tr.setAttribute('data-pax', data.novosPassageiros);
                            tr.setAttribute('data-ocup-val', data.novaOcupacao);
                            if (typeof syncTableFooterWithAllFilteredRows === 'function') {
                                syncTableFooterWithAllFilteredRows('tbl-t1');
                            }

                            const dot = btnEditDashAlvo.parentElement.querySelector('.badge-dot-obs');
                            if (dot) {
                                dot.remove();
                            }

                            btnEditDashAlvo.setAttribute('data-pax', data.novosPassageiros);
                            btnEditDashAlvo.setAttribute('data-ocup', data.novaOcupacao);
                            btnEditDashAlvo.setAttribute('data-id-veiculo', data.novoIdVeiculo);
                            btnEditDashAlvo.setAttribute('data-prefixo', data.novoPrefixo);
                            btnEditDashAlvo.setAttribute('data-empresa', data.novaEmpresa);
                            btnEditDashAlvo.setAttribute('data-obs', '');
                        }
                    }

                    const alertDiv = document.createElement('div');
                    alertDiv.style.cssText = 'position: fixed; bottom: 24px; right: 24px; z-index: 1000000; background: #0f172a; color: #ffffff; padding: 14px 22px; border-radius: 12px; font-weight: 700; font-size: 0.9rem; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.3); display: flex; align-items: center; gap: 8px; border-left: 5px solid #22c55e; transition: all 0.3s;';
                    alertDiv.innerHTML = `<span>✓ Registro atualizado com sucesso! A observação foi concluída.</span>`;
                    document.body.appendChild(alertDiv);
                    setTimeout(() => {
                        alertDiv.style.opacity = '0';
                        alertDiv.style.transform = 'translateY(10px)';
                        setTimeout(() => alertDiv.remove(), 300);
                    }, 3500);
                } else {
                    alert(data.message || 'Erro ao salvar alterações.');
                }
            })
            .catch(err => {
                if (btnConfirm) {
                    btnConfirm.disabled = false;
                    btnConfirm.textContent = 'Sim, Confirmar';
                }
                alert('Erro de comunicação ao salvar as alterações do registro.');
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            [
                { id: 'modalObservacaoSessao', close: fecharModalObservacaoSessao },
                { id: 'modalEdicaoDashboard', close: fecharModalEdicaoDashboard },
                { id: 'modalConfirmarEdicaoDash', close: fecharModalConfirmarEdicaoDash },
                { id: 'modalFiltrosAvancadosGrafico', close: fecharModalFiltrosAvancadosGrafico }
            ].forEach(function(m) {
                var el = document.getElementById(m.id);
                if (el) {
                    el.addEventListener('click', function(e) {
                        if (e.target === el) {
                            m.close();
                        }
                    });
                }
            });
        });

        // ==========================================
        // CONTROLE DA VISÃO DE GRÁFICOS DO DASHBOARD
        // ==========================================
        const cbDashChartData = <?php echo json_encode($chartDataPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        let cbChartInstance = null;
        let currentChartType = '<?php echo htmlspecialchars($graficoTipoAtivo); ?>' || 'pie';
        let cbChartTypeChosen = false;
        let cbChartsGenerated = { pie: false, line: false, bar: false };
        let cbChartGenerated = false;
        const cbChartTypeLabels = {
            pie: '🍕 1. Embarque e Desembarque (Gráfico de Pizza)',
            line: '📈 2. Ocupação por Horário (Gráfico de Linhas)',
            bar: '📊 3. Ocupação por Linha (Gráfico de Barras)'
        };

        function resetarEstadoGraficos() {
            cbChartTypeChosen = false;
            cbChartsGenerated = { pie: false, line: false, bar: false };
            syncChartTypeUI(currentChartType || 'pie');
            mostrarEstadoAguardandoGerarGrafico();
        }

        function mostrarEstadoAguardandoGerarGrafico() {
            cbChartGenerated = false;
            if (cbChartInstance) {
                try { cbChartInstance.destroy(); } catch (e) {}
                cbChartInstance = null;
            }
            const pendingBox = document.getElementById('chartPendingGenerate');
            const splitBody = document.getElementById('chart-split-body');
            const emptyMsg = document.getElementById('chartEmptyMessage');
            const pendingTitle = document.getElementById('chartPendingTitle');
            const pendingDesc = document.getElementById('chartPendingDesc');
            const btnGerar = document.getElementById('btnGerarGraficoDashboard');

            if (pendingTitle && pendingDesc && btnGerar) {
                if (!cbChartTypeChosen) {
                    pendingTitle.textContent = 'Selecione um gráfico para gerar';
                    pendingDesc.textContent = 'Clique em um dos botões de tipo de gráfico acima (Pizza, Linhas ou Barras) e depois clique em Gerar Gráfico para visualizar cada gráfico separadamente.';
                    btnGerar.disabled = true;
                    btnGerar.style.opacity = '0.5';
                    btnGerar.style.cursor = 'not-allowed';
                    btnGerar.style.background = '#2563eb';
                } else {
                    const labelSelecionado = cbChartTypeLabels[currentChartType] || 'Gráfico selecionado';
                    pendingTitle.textContent = labelSelecionado;
                    pendingDesc.textContent = 'Ajuste os filtros desejados e clique no botão abaixo para gerar este gráfico separadamente.';
                    btnGerar.disabled = false;
                    btnGerar.style.opacity = '1';
                    btnGerar.style.cursor = 'pointer';
                    btnGerar.style.background = '#2563eb';
                }
            }

            if (pendingBox) pendingBox.style.display = 'flex';
            if (splitBody) splitBody.style.display = 'none';
            if (emptyMsg) emptyMsg.style.display = 'none';
        }

        function gerarGraficoDashboard() {
            if (!cbChartTypeChosen || !currentChartType) {
                alert('Clique primeiro em um dos botões de gráfico acima (Pizza, Linhas ou Barras).');
                return;
            }
            cbChartsGenerated[currentChartType] = true;
            cbChartGenerated = true;
            const pendingBox = document.getElementById('chartPendingGenerate');
            if (pendingBox) pendingBox.style.display = 'none';
            renderChart(currentChartType);
        }

        function selecionarTipoGrafico(type) {
            if (!type) type = 'pie';
            cbChartTypeChosen = true;
            syncChartTypeUI(type);
            if (cbChartsGenerated[type]) {
                renderChart(type);
            } else {
                mostrarEstadoAguardandoGerarGrafico();
            }
        }

        function openChartContainer() {
            const chartContainer = document.getElementById('container-dash-charts');
            if (!chartContainer) return;
            const tableContainer = document.getElementById('container-dash-t1');
            const topFilterCard = document.getElementById('card-filtros-topo');
            const topKpisCard = document.getElementById('card-kpis-topo');
            const visaoInput = document.getElementById('dash_input_visao');

            if (tableContainer) tableContainer.style.display = 'none';
            if (topFilterCard) topFilterCard.style.display = 'none';
            if (topKpisCard) topKpisCard.style.display = 'none';
            if (chartContainer) chartContainer.style.display = 'block';
            if (visaoInput) visaoInput.value = 'graficos';

            resetarEstadoGraficos();

            if (chartContainer && typeof chartContainer.scrollIntoView === 'function') {
                chartContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        function closeChartContainer() {
            const tableContainer = document.getElementById('container-dash-t1');
            const chartContainer = document.getElementById('container-dash-charts');
            const topFilterCard = document.getElementById('card-filtros-topo');
            const topKpisCard = document.getElementById('card-kpis-topo');
            const visaoInput = document.getElementById('dash_input_visao');

            if (chartContainer) chartContainer.style.display = 'none';
            if (tableContainer) tableContainer.style.display = 'block';
            if (topFilterCard) topFilterCard.style.display = 'block';
            if (topKpisCard) topKpisCard.style.display = 'grid';
            if (visaoInput) visaoInput.value = 'tabela';

            if (tableContainer && typeof tableContainer.scrollIntoView === 'function') {
                tableContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        function abrirModalFiltrosAvancadosGrafico() {
            const modal = document.getElementById('modalFiltrosAvancadosGrafico');
            if (modal) {
                modal.classList.add('active');
                modal.style.display = 'flex';
            }
        }

        function fecharModalFiltrosAvancadosGrafico() {
            const modal = document.getElementById('modalFiltrosAvancadosGrafico');
            if (modal) {
                modal.classList.remove('active');
                modal.style.display = 'none';
            }
        }

        function syncChartTypeUI(type) {
            if (!type) type = 'pie';
            currentChartType = type;

            const sideTypeInput = document.getElementById('input_side_grafico_tipo');
            if (sideTypeInput) sideTypeInput.value = type;
            const modalTypeInput = document.getElementById('input_modal_grafico_tipo');
            if (modalTypeInput) modalTypeInput.value = type;

            const btnPie = document.getElementById('btnChartTypePie');
            const btnLine = document.getElementById('btnChartTypeLine');
            const btnBar = document.getElementById('btnChartTypeBar');

            if (btnPie) btnPie.classList.toggle('active', cbChartTypeChosen && type === 'pie');
            if (btnLine) btnLine.classList.toggle('active', cbChartTypeChosen && type === 'line');
            if (btnBar) btnBar.classList.toggle('active', cbChartTypeChosen && type === 'bar');

            const sideLinhaSingle = document.getElementById('side-filter-group-linha-single');
            const sideLinhasMulti = document.getElementById('side-filter-group-linhas-multi');
            const sideSelectLinha = document.getElementById('side_select_idLinha');
            const sideChkLinhas = document.querySelectorAll('.chk-linha-comp');

            if (sideLinhaSingle && sideLinhasMulti) {
                if (type === 'bar' || type === 'line') {
                    sideLinhaSingle.style.display = 'none';
                    sideLinhasMulti.style.display = 'flex';
                    if (sideSelectLinha) sideSelectLinha.disabled = true;
                    sideChkLinhas.forEach(chk => { chk.disabled = false; });
                } else {
                    sideLinhaSingle.style.display = 'flex';
                    sideLinhasMulti.style.display = 'none';
                    if (sideSelectLinha) sideSelectLinha.disabled = false;
                    sideChkLinhas.forEach(chk => { chk.disabled = true; });
                }
            }

            const modalLinhaSingle = document.getElementById('modal-filter-group-linha-single');
            const modalLinhasMulti = document.getElementById('modal-filter-group-linhas-multi');
            const modalSelectLinha = document.getElementById('modal_select_idLinha');
            const modalChkLinhas = document.querySelectorAll('.chk-linha-comp-modal');

            if (modalLinhaSingle && modalLinhasMulti) {
                if (type === 'bar' || type === 'line') {
                    modalLinhaSingle.style.display = 'none';
                    modalLinhasMulti.style.display = 'block';
                    if (modalSelectLinha) modalSelectLinha.disabled = true;
                    modalChkLinhas.forEach(chk => { chk.disabled = false; });
                } else {
                    modalLinhaSingle.style.display = 'block';
                    modalLinhasMulti.style.display = 'none';
                    if (modalSelectLinha) modalSelectLinha.disabled = false;
                    modalChkLinhas.forEach(chk => { chk.disabled = true; });
                }
            }

            const sideLocalGroup = document.getElementById('side-filter-group-local');
            if (sideLocalGroup) {
                sideLocalGroup.style.display = (type === 'line') ? 'flex' : 'none';
            }
        }

        function renderChart(type) {
            cbChartTypeChosen = true;
            syncChartTypeUI(type);
            type = currentChartType || 'pie';
            cbChartsGenerated[type] = true;
            cbChartGenerated = true;

            const pendingBox = document.getElementById('chartPendingGenerate');
            if (pendingBox) pendingBox.style.display = 'none';

            const canvasWrapper = document.getElementById('chartCanvasWrapper');
            const splitBody = document.getElementById('chart-split-body');
            const emptyMsg = document.getElementById('chartEmptyMessage');
            const canvas = document.getElementById('cbDashboardCanvas');

            if (!canvas) return;

            renderChartInfoPanel(type);

            if (canvasWrapper) {
                if (type === 'pie') {
                    canvasWrapper.style.maxWidth = '500px';
                    canvasWrapper.style.height = '390px';
                    canvasWrapper.style.margin = '0 auto';
                } else {
                    canvasWrapper.style.maxWidth = '100%';
                    canvasWrapper.style.height = '430px';
                    canvasWrapper.style.margin = '0';
                }
            }

            const emb = (cbDashChartData && cbDashChartData.embarques) ? parseInt(cbDashChartData.embarques, 10) : 0;
            const des = (cbDashChartData && cbDashChartData.desembarques) ? parseInt(cbDashChartData.desembarques, 10) : 0;
            const total = emb + des;

            if (total === 0 && (!cbDashChartData || (!cbDashChartData.totalRegistros && !cbDashChartData.totalPassageiros))) {
                if (splitBody) splitBody.style.display = 'none';
                if (canvasWrapper) canvasWrapper.style.display = 'none';
                if (emptyMsg) emptyMsg.style.display = 'block';
                return;
            }

            if (splitBody) splitBody.style.display = 'flex';
            if (canvasWrapper) canvasWrapper.style.display = 'flex';
            if (emptyMsg) emptyMsg.style.display = 'none';

            if (cbChartInstance) {
                try { cbChartInstance.destroy(); } catch(e) {}
                cbChartInstance = null;
            }

            const lineColorsPalette = [
                { border: '#2563eb', bg: 'rgba(37, 99, 235, 0.15)' },
                { border: '#10b981', bg: 'rgba(16, 185, 129, 0.15)' },
                { border: '#f59e0b', bg: 'rgba(245, 158, 11, 0.15)' },
                { border: '#8b5cf6', bg: 'rgba(139, 92, 246, 0.15)' },
                { border: '#ec4899', bg: 'rgba(236, 72, 153, 0.15)' },
                { border: '#06b6d4', bg: 'rgba(6, 182, 212, 0.15)' },
                { border: '#ea580c', bg: 'rgba(234, 88, 12, 0.15)' },
                { border: '#6366f1', bg: 'rgba(99, 102, 241, 0.15)' },
                { border: '#14b8a6', bg: 'rgba(20, 184, 166, 0.15)' },
                { border: '#e11d48', bg: 'rgba(225, 29, 72, 0.15)' }
            ];

            if (typeof Chart !== 'undefined') {
                const ctx = canvas.getContext('2d');

                if (type === 'pie') {
                    const piePlugins = (typeof ChartDataLabels !== 'undefined') ? [ChartDataLabels] : [];
                    cbChartInstance = new Chart(ctx, {
                        type: 'pie',
                        plugins: piePlugins,
                        data: {
                            labels: ['Embarque', 'Desembarque'],
                            datasets: [{
                                label: 'Passageiros',
                                data: [emb, des],
                                backgroundColor: ['#10b981', '#f43f5e'],
                                hoverBackgroundColor: ['#059669', '#e11d48'],
                                borderColor: '#ffffff',
                                borderWidth: 3
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                datalabels: {
                                    display: true,
                                    color: '#ffffff',
                                    font: { family: "'Inter', sans-serif", weight: '700', size: 13 },
                                    formatter: function(val) {
                                        if (!val || total <= 0) return '';
                                        return ((val / total) * 100).toFixed(1) + '%';
                                    }
                                },
                                title: {
                                    display: true,
                                    text: 'Distribuição Geral: Embarque vs. Desembarque',
                                    font: { family: "'Inter', sans-serif", size: 15, weight: 'bold' },
                                    color: '#0f172a',
                                    padding: { top: 6, bottom: 4 }
                                },
                                subtitle: {
                                    display: true,
                                    text: 'Proporção do fluxo total de passageiros auditados (' + Number(total).toLocaleString('pt-BR') + ' pass.)',
                                    font: { family: "'Inter', sans-serif", size: 11, weight: '500' },
                                    color: '#64748b',
                                    padding: { bottom: 14 }
                                },
                                legend: {
                                    position: 'bottom',
                                    labels: {
                                        font: { family: "'Inter', sans-serif", size: 13, weight: 'bold' },
                                        padding: 22,
                                        usePointStyle: true,
                                        pointStyle: 'circle',
                                        generateLabels: function(chart) {
                                            const original = Chart.overrides.pie.plugins.legend.labels.generateLabels(chart);
                                            return original.map(lbl => {
                                                const val = lbl.index === 0 ? emb : des;
                                                const pct = total > 0 ? ((val / total) * 100).toFixed(1) + '%' : '0%';
                                                lbl.text = lbl.text + ': ' + Number(val).toLocaleString('pt-BR') + ' pass. (' + pct + ')';
                                                return lbl;
                                            });
                                        }
                                    }
                                },
                                tooltip: {
                                    backgroundColor: '#0f172a',
                                    titleFont: { size: 13, weight: 'bold' },
                                    bodyFont: { size: 13 },
                                    padding: 12,
                                    cornerRadius: 8,
                                    callbacks: {
                                        label: function(context) {
                                            const val = context.parsed || 0;
                                            const pct = total > 0 ? ((val / total) * 100).toFixed(1) + '%' : '0%';
                                            return ' ' + context.label + ': ' + Number(val).toLocaleString('pt-BR') + ' pass. (' + pct + ')';
                                        }
                                    }
                                }
                            }
                        }
                    });
                } else if (type === 'bar') {
                    const linhasLabels = (cbDashChartData.linhas && cbDashChartData.linhas.labels) || [];
                    const linhasOcup = (cbDashChartData.linhas && cbDashChartData.linhas.ocupacao) || [];
                    const linhasPax = (cbDashChartData.linhas && cbDashChartData.linhas.passageiros) || [];
                    const linhasDesc = (cbDashChartData.linhas && cbDashChartData.linhas.fullLabels) || [];
                    const linhasEmb = (cbDashChartData.linhas && cbDashChartData.linhas.embarques) || [];
                    const linhasDes = (cbDashChartData.linhas && cbDashChartData.linhas.desembarques) || [];

                    const barColors = lineColorsPalette.map(c => c.border);
                    const barHoverColors = ['#1d4ed8', '#059669', '#d97706', '#7c3aed', '#db2777', '#0891b2', '#c2410c', '#4f46e5', '#0d9488', '#be123c'];

                    cbChartInstance = new Chart(ctx, {
                        type: 'bar',
                        data: {
                            labels: linhasLabels.length > 0 ? linhasLabels : ['Sem dados'],
                            datasets: [{
                                label: 'Ocupação Média (%)',
                                data: linhasOcup.length > 0 ? linhasOcup : [0],
                                backgroundColor: barColors.slice(0, Math.max(linhasLabels.length, 1)),
                                hoverBackgroundColor: barHoverColors.slice(0, Math.max(linhasLabels.length, 1)),
                                borderRadius: 8,
                                borderWidth: 1,
                                borderColor: '#ffffff',
                                maxBarThickness: 58
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            scales: {
                                x: {
                                    title: { display: true, text: 'Linhas Comparadas', color: '#334155', font: { family: "'Inter', sans-serif", size: 12, weight: 'bold' } },
                                    grid: { display: false },
                                    ticks: { font: { family: "'Inter', sans-serif", size: 11, weight: 'bold' }, color: '#1e293b' }
                                },
                                y: {
                                    title: { display: true, text: 'Taxa de Ocupação Média (%)', color: '#334155', font: { family: "'Inter', sans-serif", size: 12, weight: 'bold' } },
                                    beginAtZero: true,
                                    min: 0,
                                    max: 120,
                                    ticks: { stepSize: 20, precision: 0, callback: function(value) { return value + '%'; } },
                                    grid: { color: '#f1f5f9' }
                                }
                            },
                            plugins: {
                                title: { display: true, text: 'Ocupação Média dos Ônibus por Linha', font: { family: "'Inter', sans-serif", size: 15, weight: 'bold' }, color: '#0f172a', padding: { top: 6, bottom: 4 } },
                                subtitle: { display: true, text: 'Percentual de ocupação média auditada dos veículos por linha (escala até 120%)', font: { family: "'Inter', sans-serif", size: 11, weight: '500' }, color: '#64748b', padding: { bottom: 14 } },
                                legend: { display: false },
                                tooltip: {
                                    backgroundColor: '#0f172a', titleFont: { size: 13, weight: 'bold' }, bodyFont: { size: 12 }, padding: 12, cornerRadius: 8,
                                    callbacks: {
                                        title: function(context) {
                                            const idx = context[0].dataIndex;
                                            return (linhasDesc && linhasDesc[idx]) ? linhasDesc[idx] : ('Linha ' + context[0].label);
                                        },
                                        label: function(context) {
                                            const val = context.parsed.y || 0;
                                            const idx = context.dataIndex;
                                            const p = (linhasPax && linhasPax[idx] !== undefined) ? linhasPax[idx] : 0;
                                            let txt = ' Ocupação: ' + Number(val).toLocaleString('pt-BR') + '% (' + Number(p).toLocaleString('pt-BR') + ' pass.)';
                                            if (linhasEmb && linhasDes && linhasEmb[idx] !== undefined && linhasDes[idx] !== undefined) {
                                                txt += ' [' + Number(linhasEmb[idx]).toLocaleString('pt-BR') + ' emb. / ' + Number(linhasDes[idx]).toLocaleString('pt-BR') + ' des.]';
                                            }
                                            return txt;
                                        }
                                    }
                                }
                            }
                        }
                    });
                } else if (type === 'line') {
                    const horasLabels = (cbDashChartData.horas && cbDashChartData.horas.labels) || [];
                    const lineDatasetsRaw = (cbDashChartData.horas && cbDashChartData.horas.linhasDatasets) || [];
                    let datasets = [];

                    if (lineDatasetsRaw.length > 0) {
                        datasets = lineDatasetsRaw.map((ld, idx) => {
                            const color = lineColorsPalette[idx % lineColorsPalette.length];
                            return {
                                label: ld.label || ld.numero || ('Linha ' + (idx + 1)),
                                data: (ld.ocupacao && ld.ocupacao.length > 0) ? ld.ocupacao : (ld.passageiros || []),
                                borderColor: color.border,
                                backgroundColor: color.bg,
                                pointBackgroundColor: color.border,
                                pointBorderColor: '#ffffff',
                                pointBorderWidth: 2,
                                pointRadius: function(ctx) {
                                    const val = ctx.parsed ? ctx.parsed.y : (ctx.raw || 0);
                                    return val > 0 ? 5 : 2;
                                },
                                pointHoverRadius: 7,
                                pointHitRadius: 10,
                                tension: 0.3,
                                fill: false,
                                borderWidth: 2.5
                            };
                        });
                    } else {
                        const horasPax = (cbDashChartData.horas && cbDashChartData.horas.passageiros) || [];
                        datasets = [{
                            label: 'Ocupação por Horário (%)',
                            data: horasPax.map(v => v > 0 ? 50 : 0),
                            borderColor: '#2563eb',
                            backgroundColor: 'rgba(37, 99, 235, 0.12)',
                            pointBackgroundColor: '#2563eb',
                            pointBorderColor: '#ffffff',
                            pointBorderWidth: 2.5,
                            pointRadius: function(ctx) { const val = ctx.parsed ? ctx.parsed.y : (ctx.raw || 0); return val > 0 ? 5.5 : 0; },
                            pointHoverRadius: 8,
                            pointHitRadius: 10,
                            tension: 0.3,
                            fill: true,
                            borderWidth: 3
                        }];
                    }

                    cbChartInstance = new Chart(ctx, {
                        type: 'line',
                        data: { labels: horasLabels.length > 0 ? horasLabels : ['00:00'], datasets: datasets },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: { mode: 'index', intersect: false },
                            scales: {
                                x: {
                                    title: { display: true, text: 'Horário (Linha do Tempo)', color: '#334155', font: { family: "'Inter', sans-serif", size: 12, weight: 'bold' } },
                                    grid: { display: true, color: '#f1f5f9' },
                                    ticks: { font: { family: "'Inter', sans-serif", size: 11, weight: '600' }, color: '#475569' }
                                },
                                y: {
                                    title: { display: true, text: 'Taxa de Ocupação Média (%)', color: '#334155', font: { family: "'Inter', sans-serif", size: 12, weight: 'bold' } },
                                    min: 0, max: 120,
                                    ticks: { stepSize: 20, callback: function(value) { return value + '%'; } },
                                    grid: { color: '#f1f5f9' }
                                }
                            },
                            plugins: {
                                title: { display: true, text: 'Ocupação Média por Horário e Linha', font: { family: "'Inter', sans-serif", size: 15, weight: 'bold' }, color: '#0f172a', padding: { top: 6, bottom: 4 } },
                                subtitle: { display: true, text: 'Evolução horária da taxa de ocupação dos ônibus para cada linha selecionada (0% a 120%)', font: { family: "'Inter', sans-serif", size: 11, weight: '500' }, color: '#64748b', padding: { bottom: 12 } },
                                legend: { display: true, position: 'bottom', labels: { font: { family: "'Inter', sans-serif", size: 11, weight: 'bold' }, padding: 14, usePointStyle: true, pointStyle: 'circle', boxWidth: 8 } },
                                tooltip: {
                                    backgroundColor: '#0f172a', titleFont: { size: 13, weight: 'bold' }, bodyFont: { size: 12 }, padding: 12, cornerRadius: 8,
                                    callbacks: {
                                        title: function(context) { return '⏰ Horário: ' + context[0].label; },
                                        label: function(context) {
                                            const val = context.parsed.y || 0;
                                            const ld = lineDatasetsRaw[context.datasetIndex];
                                            let extra = '';
                                            if (ld && ld.passageiros && ld.passageiros[context.dataIndex] !== undefined) {
                                                extra = ' (' + Number(ld.passageiros[context.dataIndex]).toLocaleString('pt-BR') + ' pass.)';
                                            }
                                            return ' ' + context.dataset.label + ': ' + val + '% ocup.' + extra;
                                        }
                                    }
                                }
                            }
                        }
                    });
                }
            } else {
                if (type === 'line') {
                    renderNativeCanvasLineChart(canvas);
                } else if (type === 'bar') {
                    const linhasLabels = (cbDashChartData.linhas && cbDashChartData.linhas.labels) || [];
                    const linhasPax = (cbDashChartData.linhas && cbDashChartData.linhas.passageiros) || [];
                    const linhasOcup = (cbDashChartData.linhas && cbDashChartData.linhas.ocupacao) || [];
                    const linhasDesc = (cbDashChartData.linhas && cbDashChartData.linhas.fullLabels) || [];
                    renderNativeCanvasBarChart(canvas, linhasLabels, linhasOcup, linhasPax, linhasDesc);
                } else {
                    renderNativeCanvasPieChart(canvas, emb, des);
                }
            }
        }

        function limitarLinhasComparar(el) {
            const checked = document.querySelectorAll('.chk-linha-comp:checked');
            const badge = document.getElementById('side-linhas-count-badge');
            if (checked.length > 10) {
                if (el) el.checked = false;
                alert('Você pode selecionar no máximo 10 linhas para comparar.');
            }
            const currentChecked = document.querySelectorAll('.chk-linha-comp:checked');
            if (badge) {
                badge.textContent = currentChecked.length + '/10 selecionadas';
            }
        }

        function limitarLinhasCompararModal(el) {
            const checked = document.querySelectorAll('.chk-linha-comp-modal:checked');
            const badge = document.getElementById('modal-linhas-count-badge');
            if (checked.length > 10) {
                if (el) el.checked = false;
                alert('Você pode selecionar no máximo 10 linhas para comparar.');
            }
            const currentChecked = document.querySelectorAll('.chk-linha-comp-modal:checked');
            if (badge) {
                badge.textContent = currentChecked.length + '/10 selecionadas';
            }
        }

        function renderNativeCanvasBarChart(canvas, labels, ocupValues, paxValues, fullLabels) {
            const ctx = canvas.getContext('2d');
            const parentWidth = (canvas.parentElement && canvas.parentElement.clientWidth) ? canvas.parentElement.clientWidth : 800;
            const width = Math.min(parentWidth, 1020);
            const height = 400;
            canvas.width = width;
            canvas.height = height;
            ctx.clearRect(0, 0, width, height);
            ctx.font = 'bold 15px Inter, sans-serif';
            ctx.fillStyle = '#0f172a';
            ctx.textAlign = 'center';
            ctx.fillText('Ocupação Média dos Ônibus por Linha', width / 2, 22);
            if (!labels || labels.length === 0) {
                ctx.fillStyle = '#64748b';
                ctx.font = '14px Inter, sans-serif';
                ctx.fillText('Nenhum dado de linhas encontrado.', width / 2, height / 2);
                return;
            }
            const paddingLeft = 55, paddingRight = 30, paddingTop = 45, paddingBottom = 55;
            const plotWidth = width - paddingLeft - paddingRight;
            const plotHeight = height - paddingTop - paddingBottom;
            const maxVal = 120;
            const barColors = ['#2563eb', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ea580c', '#6366f1', '#14b8a6', '#e11d48'];
            const barWidth = Math.min(55, (plotWidth / labels.length) * 0.6);
            const gap = plotWidth / labels.length;
            ctx.lineWidth = 1;
            for (let pct = 0; pct <= 120; pct += 20) {
                const yPos = height - paddingBottom - ((pct / maxVal) * plotHeight);
                ctx.beginPath();
                ctx.strokeStyle = pct === 0 ? '#94a3b8' : '#e2e8f0';
                ctx.moveTo(paddingLeft, yPos);
                ctx.lineTo(width - paddingRight, yPos);
                ctx.stroke();
                ctx.font = '10px Inter, sans-serif';
                ctx.fillStyle = '#64748b';
                ctx.textAlign = 'right';
                ctx.fillText(pct + '%', paddingLeft - 6, yPos + 3);
            }
            labels.forEach((lbl, i) => {
                const val = (ocupValues && ocupValues[i] !== undefined) ? ocupValues[i] : 0;
                const barH = Math.min(plotHeight, (val / maxVal) * plotHeight);
                const x = paddingLeft + (i * gap) + (gap - barWidth) / 2;
                const y = height - paddingBottom - barH;
                ctx.fillStyle = barColors[i % barColors.length];
                ctx.fillRect(x, y, barWidth, barH);
                ctx.font = 'bold 10px Inter, sans-serif';
                ctx.fillStyle = '#1e293b';
                ctx.textAlign = 'center';
                ctx.fillText(val + '%', x + barWidth / 2, y - 6);
                ctx.font = 'bold 11px Inter, sans-serif';
                ctx.fillStyle = '#334155';
                ctx.fillText(lbl, x + barWidth / 2, height - paddingBottom + 18);
            });
            ctx.font = 'bold 12px Inter, sans-serif';
            ctx.fillStyle = '#1e293b';
            ctx.textAlign = 'center';
            ctx.fillText('Linhas Comparadas (Ocupação Média %)', paddingLeft + plotWidth / 2, height - 12);
        }

        function renderNativeCanvasLineChart(canvas) {
            const ctx = canvas.getContext('2d');
            const parentWidth = (canvas.parentElement && canvas.parentElement.clientWidth) ? canvas.parentElement.clientWidth : 800;
            const width = Math.min(parentWidth, 1020);
            const height = 400;
            canvas.width = width;
            canvas.height = height;
            ctx.clearRect(0, 0, width, height);
            ctx.font = 'bold 15px Inter, sans-serif';
            ctx.fillStyle = '#0f172a';
            ctx.textAlign = 'center';
            ctx.fillText('Ocupação Média por Horário e Linha', width / 2, 22);
            const labels = (cbDashChartData.horas && cbDashChartData.horas.labels) || [];
            const lineDatasetsRaw = (cbDashChartData.horas && cbDashChartData.horas.linhasDatasets) || [];
            const fallbackValues = (cbDashChartData.horas && cbDashChartData.horas.passageiros) || [];
            if (!labels || labels.length === 0) {
                ctx.fillStyle = '#64748b';
                ctx.font = '14px Inter, sans-serif';
                ctx.fillText('Nenhum dado de horário encontrado.', width / 2, height / 2);
                return;
            }
            const paddingLeft = 55, paddingRight = 30, paddingTop = 45, paddingBottom = 60;
            const plotWidth = width - paddingLeft - paddingRight;
            const plotHeight = height - paddingTop - paddingBottom;
            const maxVal = 120;
            const stepX = (labels.length > 1) ? (plotWidth / (labels.length - 1)) : (plotWidth / 2);
            ctx.lineWidth = 1;
            for (let pct = 0; pct <= 120; pct += 20) {
                const yPos = paddingTop + plotHeight - ((pct / maxVal) * plotHeight);
                ctx.beginPath();
                ctx.strokeStyle = pct === 0 ? '#94a3b8' : '#e2e8f0';
                ctx.moveTo(paddingLeft, yPos);
                ctx.lineTo(width - paddingRight, yPos);
                ctx.stroke();
                ctx.font = '10px Inter, sans-serif';
                ctx.fillStyle = '#64748b';
                ctx.textAlign = 'right';
                ctx.fillText(pct + '%', paddingLeft - 6, yPos + 3);
            }
            ctx.beginPath();
            ctx.strokeStyle = '#cbd5e1';
            ctx.lineWidth = 1.5;
            ctx.moveTo(paddingLeft, height - paddingBottom);
            ctx.lineTo(width - paddingRight, height - paddingBottom);
            ctx.stroke();
            ctx.fillStyle = '#475569';
            ctx.font = '10px Inter, sans-serif';
            ctx.textAlign = 'center';
            labels.forEach((lbl, i) => {
                const x = paddingLeft + (labels.length > 1 ? i * stepX : plotWidth / 2);
                ctx.fillText(lbl, x, height - paddingBottom + 16);
            });
            const lineColors = ['#2563eb', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ea580c', '#6366f1', '#14b8a6', '#e11d48'];
            if (lineDatasetsRaw.length > 0) {
                lineDatasetsRaw.forEach((ld, idx) => {
                    const color = lineColors[idx % lineColors.length];
                    const vals = (ld.ocupacao && ld.ocupacao.length > 0) ? ld.ocupacao : (ld.passageiros || []);
                    ctx.beginPath();
                    ctx.strokeStyle = color;
                    ctx.lineWidth = 2.5;
                    vals.forEach((val, i) => {
                        const x = paddingLeft + (labels.length > 1 ? i * stepX : plotWidth / 2);
                        const y = paddingTop + plotHeight - ((val / maxVal) * plotHeight);
                        if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
                    });
                    ctx.stroke();
                    vals.forEach((val, i) => {
                        if (val > 0) {
                            const x = paddingLeft + (labels.length > 1 ? i * stepX : plotWidth / 2);
                            const y = paddingTop + plotHeight - ((val / maxVal) * plotHeight);
                            ctx.beginPath(); ctx.arc(x, y, 4, 0, 2 * Math.PI);
                            ctx.fillStyle = color; ctx.fill();
                            ctx.lineWidth = 1.5; ctx.strokeStyle = '#ffffff'; ctx.stroke();
                        }
                    });
                });
            } else {
                ctx.beginPath();
                ctx.strokeStyle = '#2563eb';
                ctx.lineWidth = 3;
                fallbackValues.forEach((val, i) => {
                    const x = paddingLeft + (labels.length > 1 ? i * stepX : plotWidth / 2);
                    const y = paddingTop + plotHeight - ((val / maxVal) * plotHeight);
                    if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
                });
                ctx.stroke();
            }
            ctx.font = 'bold 12px Inter, sans-serif';
            ctx.fillStyle = '#1e293b';
            ctx.textAlign = 'center';
            ctx.fillText('Horário (Ocupação Média %)', paddingLeft + plotWidth / 2, height - 14);
        }

        function renderNativeCanvasPieChart(canvas, emb, des) {
            const ctx = canvas.getContext('2d');
            const parentWidth = (canvas.parentElement && canvas.parentElement.clientWidth) ? canvas.parentElement.clientWidth : 500;
            const width = Math.min(parentWidth, 560);
            const height = 360;
            canvas.width = width;
            canvas.height = height;
            ctx.clearRect(0, 0, width, height);
            ctx.font = 'bold 15px Inter, sans-serif';
            ctx.fillStyle = '#0f172a';
            ctx.textAlign = 'center';
            ctx.fillText('Distribuição Geral: Embarque vs. Desembarque', width / 2, 22);
            const total = emb + des;
            if (total === 0) {
                ctx.fillStyle = '#64748b'; ctx.font = '14px Inter, sans-serif'; ctx.textAlign = 'center';
                ctx.fillText('Nenhum dado retornado para os filtros atuais.', width / 2, height / 2);
                return;
            }
            const centerX = width / 2, centerY = height / 2, radius = Math.min(centerX, centerY) - 45;
            const pctEmb = emb / total, angleEmb = pctEmb * 2 * Math.PI;
            ctx.beginPath(); ctx.moveTo(centerX, centerY); ctx.arc(centerX, centerY, radius, 0, angleEmb); ctx.closePath();
            ctx.fillStyle = '#10b981'; ctx.fill(); ctx.lineWidth = 2; ctx.strokeStyle = '#ffffff'; ctx.stroke();
            if (pctEmb > 0.05) {
                const midAngleEmb = angleEmb / 2, textDist = radius * 0.62;
                ctx.font = '700 13px Inter, sans-serif'; ctx.fillStyle = '#ffffff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                ctx.fillText((pctEmb * 100).toFixed(1) + '%', centerX + Math.cos(midAngleEmb) * textDist, centerY + Math.sin(midAngleEmb) * textDist);
            }
            ctx.beginPath(); ctx.moveTo(centerX, centerY); ctx.arc(centerX, centerY, radius, angleEmb, 2 * Math.PI); ctx.closePath();
            ctx.fillStyle = '#f43f5e'; ctx.fill(); ctx.lineWidth = 2; ctx.strokeStyle = '#ffffff'; ctx.stroke();
            if ((1 - pctEmb) > 0.05) {
                const midAngleDes = angleEmb + ((2 * Math.PI - angleEmb) / 2), textDist = radius * 0.62;
                ctx.font = '700 13px Inter, sans-serif'; ctx.fillStyle = '#ffffff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                ctx.fillText(((1 - pctEmb) * 100).toFixed(1) + '%', centerX + Math.cos(midAngleDes) * textDist, centerY + Math.sin(midAngleDes) * textDist);
            }
            const legY = height - 16;
            ctx.beginPath(); ctx.arc(centerX - 130, legY, 6, 0, 2 * Math.PI); ctx.fillStyle = '#10b981'; ctx.fill();
            ctx.font = 'bold 13px Inter, sans-serif'; ctx.fillStyle = '#1e293b'; ctx.textAlign = 'left';
            ctx.fillText('Embarque: ' + emb.toLocaleString('pt-BR') + ' (' + (pctEmb * 100).toFixed(1) + '%)', centerX - 118, legY + 4);
            ctx.beginPath(); ctx.arc(centerX + 60, legY, 6, 0, 2 * Math.PI); ctx.fillStyle = '#f43f5e'; ctx.fill();
            ctx.fillText('Desembarque: ' + des.toLocaleString('pt-BR') + ' (' + ((1 - pctEmb) * 100).toFixed(1) + '%)', centerX + 72, legY + 4);
        }

        function renderChartInfoPanel(type) {
            const panel = document.getElementById('chart-info-panel-left');
            if (!panel) return;
            const emb = (cbDashChartData && cbDashChartData.embarques) ? parseInt(cbDashChartData.embarques, 10) : 0;
            const des = (cbDashChartData && cbDashChartData.desembarques) ? parseInt(cbDashChartData.desembarques, 10) : 0;
            const total = emb + des;
            const linhaNomeFiltro = (cbDashChartData && cbDashChartData.linhaFiltroNome) ? cbDashChartData.linhaFiltroNome : 'Todas as Linhas Auditadas';
            let html = '';

            if (type === 'pie') {
                const pctEmb = total > 0 ? ((emb / total) * 100).toFixed(1) : '0.0';
                const pctDes = total > 0 ? ((des / total) * 100).toFixed(1) : '0.0';
                const diff = emb - des;
                const diffSign = diff > 0 ? '+' : '';
                const diffDesc = diff > 0 ? 'Embarques superam desembarques' : (diff < 0 ? 'Desembarques superam embarques' : 'Fluxo equilibrado');
                html = `
                    <div style="font-weight: 800; font-size: 0.84rem; color: #0f172a; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; padding-bottom: 8px;">
                        <span>🍕 Detalhes do Gráfico</span>
                        <span style="font-size: 0.7rem; font-weight: 700; color: #10b981; background: #ecfdf5; padding: 2px 7px; border-radius: 8px; border: 1px solid #a7f3d0;">Proporção</span>
                    </div>
                    <div style="background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 10px; padding: 10px 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.02);">
                        <div style="font-size: 0.68rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.3px;">Linha Analisada</div>
                        <div style="font-size: 0.86rem; font-weight: 800; color: #1e3a8a; margin-top: 3px; word-break: break-word; display: flex; align-items: center; gap: 6px;">
                            <span>🚌</span>
                            <span>${escapeHtml(linhaNomeFiltro)}</span>
                        </div>
                    </div>
                    <div style="background: #ffffff; border: 1.5px solid #a7f3d0; border-radius: 10px; padding: 10px 12px; border-left: 5px solid #10b981;">
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <span style="font-size: 0.72rem; font-weight: 700; color: #047857; text-transform: uppercase;">↑ Embarques</span>
                            <span style="font-size: 1.05rem; font-weight: 800; color: #059669;">${pctEmb}%</span>
                        </div>
                        <div style="font-size: 1.15rem; font-weight: 800; color: #065f46; margin-top: 2px;">
                            ${Number(emb).toLocaleString('pt-BR')} <span style="font-size: 0.72rem; font-weight: 600; color: #059669;">passageiros</span>
                        </div>
                    </div>
                    <div style="background: #ffffff; border: 1.5px solid #fecdd3; border-radius: 10px; padding: 10px 12px; border-left: 5px solid #f43f5e;">
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <span style="font-size: 0.72rem; font-weight: 700; color: #be123c; text-transform: uppercase;">↓ Desembarques</span>
                            <span style="font-size: 1.05rem; font-weight: 800; color: #e11d48;">${pctDes}%</span>
                        </div>
                        <div style="font-size: 1.15rem; font-weight: 800; color: #9f1239; margin-top: 2px;">
                            ${Number(des).toLocaleString('pt-BR')} <span style="font-size: 0.72rem; font-weight: 600; color: #e11d48;">passageiros</span>
                        </div>
                    </div>
                    <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 10px; padding: 10px 12px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.74rem;">
                            <span style="color: #475569; font-weight: 600;">Fluxo Total Auditado:</span>
                            <strong style="color: #1e3a8a; font-size: 0.84rem;">${Number(total).toLocaleString('pt-BR')} pass.</strong>
                        </div>
                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.74rem; margin-top: 4px;">
                            <span style="color: #475569; font-weight: 600;">Diferença Líquida:</span>
                            <strong style="color: ${diff >= 0 ? '#059669' : '#e11d48'}; font-size: 0.84rem;">${diffSign}${Number(diff).toLocaleString('pt-BR')} pass.</strong>
                        </div>
                        <div style="font-size: 0.68rem; color: #64748b; margin-top: 4px; line-height: 1.2;">
                            💡 ${diffDesc}
                        </div>
                    </div>
                `;
            } else if (type === 'bar') {
                const labels = (cbDashChartData.linhas && cbDashChartData.linhas.labels) || [];
                const fullLabels = (cbDashChartData.linhas && cbDashChartData.linhas.fullLabels) || [];
                const pax = (cbDashChartData.linhas && cbDashChartData.linhas.passageiros) || [];
                const ocups = (cbDashChartData.linhas && cbDashChartData.linhas.ocupacao) || [];
                const embs = (cbDashChartData.linhas && cbDashChartData.linhas.embarques) || [];
                const dess = (cbDashChartData.linhas && cbDashChartData.linhas.desembarques) || [];
                const totPax = pax.reduce((a, b) => a + b, 0);
                const barColors = ['#2563eb', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ea580c', '#6366f1', '#14b8a6', '#e11d48'];
                let cardsHtml = '';
                labels.forEach((lbl, i) => {
                    const p = pax[i] || 0, oc = (ocups[i] !== undefined) ? ocups[i] : 0, e = embs[i] || 0, d = dess[i] || 0;
                    const color = barColors[i % barColors.length], fullDesc = fullLabels[i] || ('Linha ' + lbl);
                    cardsHtml += `
                        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px; border-left: 4px solid ${color}; display: flex; flex-direction: column; gap: 3px;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 6px;">
                                <span style="font-family: monospace; font-weight: 800; font-size: 0.78rem; color: ${color}; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 175px;" title="${escapeHtml(fullDesc)}">${escapeHtml(fullDesc)}</span>
                                <span style="font-size: 0.72rem; font-weight: 800; color: #1e3a8a; background: #dbeafe; padding: 1px 6px; border-radius: 6px; white-space: nowrap;">${oc}% ocup.</span>
                            </div>
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 1px;">
                                <span style="font-size: 0.86rem; font-weight: 800; color: #0f172a;">${Number(p).toLocaleString('pt-BR')} <span style="font-size: 0.68rem; font-weight: 600; color: #64748b;">pass.</span></span>
                                ${(e > 0 || d > 0) ? `<span style="font-size: 0.68rem; color: #64748b;"><span style="color: #059669; font-weight: 600;">↑ ${Number(e).toLocaleString('pt-BR')}</span> &nbsp;<span style="color: #e11d48; font-weight: 600;">↓ ${Number(d).toLocaleString('pt-BR')}</span></span>` : ''}
                            </div>
                        </div>
                    `;
                });
                html = `
                    <div style="font-weight: 800; font-size: 0.84rem; color: #0f172a; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; padding-bottom: 8px;">
                        <span>📊 Ocupação por Linha</span>
                        <span style="font-size: 0.7rem; font-weight: 700; color: #2563eb; background: #eff6ff; padding: 2px 7px; border-radius: 8px; border: 1px solid #bfdbfe;">${labels.length} linhas</span>
                    </div>
                    <div style="font-size: 0.7rem; color: #64748b; line-height: 1.2;">💡 Comparativo de ocupação média e fluxo por linha:</div>
                    <div style="display: flex; flex-direction: column; gap: 6px; max-height: 290px; overflow-y: auto; padding-right: 2px;">${cardsHtml || '<div style="font-size: 0.78rem; color: #94a3b8; text-align: center; padding: 16px;">Nenhuma linha encontrada</div>'}</div>
                    <div style="background: #f1f5f9; border-radius: 8px; padding: 8px 10px; display: flex; justify-content: space-between; align-items: center; font-size: 0.76rem; border-top: 1px solid #e2e8f0;">
                        <span style="font-weight: 700; color: #334155;">Volume Total:</span>
                        <strong style="color: #1e3a8a; font-size: 0.88rem;">${Number(totPax || total).toLocaleString('pt-BR')} pass.</strong>
                    </div>
                `;
            } else if (type === 'line') {
                const horasLabels = (cbDashChartData.horas && cbDashChartData.horas.labels) || [];
                const lineDatasets = (cbDashChartData.horas && cbDashChartData.horas.linhasDatasets) || [];
                const linePalette = [
                    { border: '#2563eb' }, { border: '#10b981' }, { border: '#f59e0b' }, { border: '#8b5cf6' }, { border: '#ec4899' },
                    { border: '#06b6d4' }, { border: '#ea580c' }, { border: '#6366f1' }, { border: '#14b8a6' }, { border: '#e11d48' }
                ];
                let cardsHtml = '', somaTotalPax = 0;
                lineDatasets.forEach((ld, idx) => {
                    const color = linePalette[idx % linePalette.length];
                    const pArr = Array.isArray(ld.passageiros) ? ld.passageiros : [];
                    const p = pArr.reduce((a, b) => a + (Number(b) || 0), 0);
                    somaTotalPax += p;
                    const ocArr = Array.isArray(ld.ocupacao) ? ld.ocupacao.filter(v => Number(v) > 0) : [];
                    const avgOcupLinha = ocArr.length > 0 ? (ocArr.reduce((a, b) => a + Number(b), 0) / ocArr.length).toFixed(1) : '0.0';
                    let maxHoraVal = 0, picoHora = '—';
                    if (ld.ocupacao && ld.ocupacao.length > 0) {
                        ld.ocupacao.forEach((val, hIdx) => {
                            if (val > maxHoraVal) { maxHoraVal = val; picoHora = horasLabels[hIdx] || '—'; }
                        });
                    }
                    const embSum = (ld.embarques || []).reduce((a, b) => a + b, 0);
                    const desSum = (ld.desembarques || []).reduce((a, b) => a + b, 0);
                    cardsHtml += `
                        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px; border-left: 4px solid ${color.border}; display: flex; flex-direction: column; gap: 3px;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 6px;">
                                <span style="font-family: monospace; font-weight: 800; font-size: 0.78rem; color: ${color.border}; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 175px;" title="${escapeHtml(ld.label || ld.numero)}">${escapeHtml(ld.label || ld.numero)}</span>
                                <span style="font-size: 0.72rem; font-weight: 800; color: #1e3a8a; background: #dbeafe; padding: 1px 6px; border-radius: 6px; white-space: nowrap;">${avgOcupLinha}% ocup.</span>
                            </div>
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 1px;">
                                <span style="font-size: 0.86rem; font-weight: 800; color: #0f172a;">${Number(p).toLocaleString('pt-BR')} <span style="font-size: 0.68rem; font-weight: 600; color: #64748b;">pass.</span></span>
                                <span style="font-size: 0.68rem; font-weight: 700; color: #1e3a8a; background: #eff6ff; padding: 1px 6px; border-radius: 6px;">⏰ Pico: ${picoHora} (${maxHoraVal}% ocup.)</span>
                            </div>
                            ${(embSum > 0 || desSum > 0) ? `<div style="font-size: 0.68rem; color: #64748b; display: flex; gap: 8px; margin-top: 1px;"><span style="color: #059669; font-weight: 600;">↑ ${Number(embSum).toLocaleString('pt-BR')} emb.</span><span style="color: #e11d48; font-weight: 600;">↓ ${Number(desSum).toLocaleString('pt-BR')} des.</span></div>` : ''}
                        </div>
                    `;
                });
                html = `
                    <div style="font-weight: 800; font-size: 0.84rem; color: #0f172a; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; padding-bottom: 8px;">
                        <span>📈 Legenda por Horário</span>
                        <span style="font-size: 0.7rem; font-weight: 700; color: #2563eb; background: #eff6ff; padding: 2px 7px; border-radius: 8px; border: 1px solid #bfdbfe;">${lineDatasets.length} linhas</span>
                    </div>
                    <div style="font-size: 0.7rem; color: #64748b; line-height: 1.2;">💡 Evolução horária, totais e horários de pico por linha:</div>
                    <div style="display: flex; flex-direction: column; gap: 6px; max-height: 290px; overflow-y: auto; padding-right: 2px;">${cardsHtml || '<div style="font-size: 0.78rem; color: #94a3b8; text-align: center; padding: 16px;">Nenhuma linha comparada</div>'}</div>
                    <div style="background: #f1f5f9; border-radius: 8px; padding: 8px 10px; display: flex; justify-content: space-between; align-items: center; font-size: 0.76rem; border-top: 1px solid #e2e8f0;">
                        <span style="font-weight: 700; color: #334155;">Volume Total:</span>
                        <strong style="color: #1e3a8a; font-size: 0.88rem;">${Number(somaTotalPax || total).toLocaleString('pt-BR')} pass.</strong>
                    </div>
                `;
            }
            panel.innerHTML = html;
        }

        function exportChartToImage(format) {
            format = (format === 'jpg' || format === 'jpeg') ? 'jpeg' : 'png';
            if (!cbChartGenerated || !cbChartInstance) { alert('Clique em "Gerar Gráfico" antes de exportar.'); return; }
            const canvas = document.getElementById('cbDashboardCanvas');
            if (!canvas) { alert('Gráfico não encontrado para exportação.'); return; }
            const menu = document.getElementById('export-menu-graficos');
            if (menu) menu.style.display = 'none';

            const exportCanvas = document.createElement('canvas');
            const expCtx = exportCanvas.getContext('2d');
            const padTop = 62, padSides = 30, tipo = currentChartType || 'pie';
            const embGeral = (cbDashChartData && cbDashChartData.embarques) ? parseInt(cbDashChartData.embarques, 10) : 0;
            const desGeral = (cbDashChartData && cbDashChartData.desembarques) ? parseInt(cbDashChartData.desembarques, 10) : 0;
            const totalGeral = embGeral + desGeral;
            const linhaFiltro = (cbDashChartData && cbDashChartData.linhaFiltroNome) ? cbDashChartData.linhaFiltroNome : 'Todas as Linhas';

            let legendItems = [], totalGrupoPax = 0, totalGrupoEmb = 0, totalGrupoDes = 0;
            const barColors = ['#2563eb', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ea580c', '#6366f1', '#14b8a6', '#e11d48'];

            if (tipo === 'pie') {
                const pctEmb = totalGeral > 0 ? ((embGeral / totalGeral) * 100).toFixed(1) : '0.0';
                const pctDes = totalGeral > 0 ? ((desGeral / totalGeral) * 100).toFixed(1) : '0.0';
                legendItems.push({ color: '#10b981', title: '↑ Embarques (' + linhaFiltro + ')', metric: Number(embGeral).toLocaleString('pt-BR') + ' pass. (' + pctEmb + '%)', extra: 'Subida de passageiros' });
                legendItems.push({ color: '#f43f5e', title: '↓ Desembarques (' + linhaFiltro + ')', metric: Number(desGeral).toLocaleString('pt-BR') + ' pass. (' + pctDes + '%)', extra: 'Descida de passageiros' });
                totalGrupoPax = totalGeral; totalGrupoEmb = embGeral; totalGrupoDes = desGeral;
            } else if (tipo === 'bar') {
                const labels = (cbDashChartData.linhas && cbDashChartData.linhas.labels) || [];
                const fullLabels = (cbDashChartData.linhas && cbDashChartData.linhas.fullLabels) || [];
                const pax = (cbDashChartData.linhas && cbDashChartData.linhas.passageiros) || [];
                const ocups = (cbDashChartData.linhas && cbDashChartData.linhas.ocupacao) || [];
                const embs = (cbDashChartData.linhas && cbDashChartData.linhas.embarques) || [];
                const dess = (cbDashChartData.linhas && cbDashChartData.linhas.desembarques) || [];
                labels.forEach((lbl, i) => {
                    const p = pax[i] || 0, e = embs[i] || 0, d = dess[i] || 0, oc = (ocups[i] !== undefined) ? ocups[i] : 0;
                    totalGrupoPax += p; totalGrupoEmb += e; totalGrupoDes += d;
                    legendItems.push({ color: barColors[i % barColors.length], title: fullLabels[i] || ('Linha ' + lbl), metric: oc + '% ocup. • ' + Number(p).toLocaleString('pt-BR') + ' pass.', extra: '↑ ' + Number(e).toLocaleString('pt-BR') + ' emb.  |  ↓ ' + Number(d).toLocaleString('pt-BR') + ' des.' });
                });
            } else if (tipo === 'line') {
                const lineDatasets = (cbDashChartData.horas && cbDashChartData.horas.linhasDatasets) || [];
                const horasLabels = (cbDashChartData.horas && cbDashChartData.horas.labels) || [];
                lineDatasets.forEach((ld, idx) => {
                    const p = ld.totalPassageiros || (ld.passageiros ? ld.passageiros.reduce((a, b) => a + b, 0) : 0);
                    const e = (ld.embarques || []).reduce((a, b) => a + b, 0), d = (ld.desembarques || []).reduce((a, b) => a + b, 0);
                    const avgOcupLinha = (ld.ocupacaoMedia !== undefined) ? ld.ocupacaoMedia : 0;
                    totalGrupoPax += p; totalGrupoEmb += e; totalGrupoDes += d;
                    let maxVal = 0, picoHora = '—';
                    if (ld.ocupacao && ld.ocupacao.length > 0) {
                        ld.ocupacao.forEach((val, hIdx) => { if (val > maxVal) { maxVal = val; picoHora = horasLabels[hIdx] || '—'; } });
                    }
                    legendItems.push({ color: barColors[idx % barColors.length], title: ld.label || ld.numero || 'Linha', metric: avgOcupLinha + '% ocup. • ' + Number(p).toLocaleString('pt-BR') + ' pass. (Pico: ' + picoHora + ' - ' + maxVal + '%)', extra: '↑ ' + Number(e).toLocaleString('pt-BR') + ' emb.  |  ↓ ' + Number(d).toLocaleString('pt-BR') + ' des.' });
                });
            }

            const totalBoxHeight = 44, legendBlockHeight = 40 + (legendItems.length * 22), footerHeight = 48;
            const padBottom = 20 + totalBoxHeight + legendBlockHeight + footerHeight;
            exportCanvas.width = canvas.width + (padSides * 2);
            exportCanvas.height = canvas.height + padTop + padBottom;
            expCtx.fillStyle = '#ffffff';
            expCtx.fillRect(0, 0, exportCanvas.width, exportCanvas.height);
            expCtx.font = 'bold 16px Inter, sans-serif'; expCtx.fillStyle = '#0f172a'; expCtx.textAlign = 'left';
            expCtx.fillText('contaBuzu — Análise Operacional e Visão Gráfica', padSides, 28);
            const periodoTxt = (cbDashChartData && cbDashChartData.periodoTexto) ? cbDashChartData.periodoTexto : 'Período auditado';
            expCtx.font = '11px Inter, sans-serif'; expCtx.fillStyle = '#64748b';
            expCtx.fillText(periodoTxt, padSides, 46);
            expCtx.strokeStyle = '#e2e8f0'; expCtx.lineWidth = 1; expCtx.beginPath(); expCtx.moveTo(padSides, 54); expCtx.lineTo(exportCanvas.width - padSides, 54); expCtx.stroke();
            expCtx.drawImage(canvas, padSides, padTop);

            let curY = padTop + canvas.height + 16;
            expCtx.fillStyle = '#f8fafc'; expCtx.strokeStyle = '#cbd5e1'; expCtx.lineWidth = 1;
            expCtx.beginPath(); expCtx.rect(padSides, curY, exportCanvas.width - (padSides * 2), 34); expCtx.fill(); expCtx.stroke();
            expCtx.font = 'bold 11px Inter, sans-serif'; expCtx.fillStyle = '#0f172a'; expCtx.textAlign = 'left';
            expCtx.fillText('TOTAL CONSOLIDADO:', padSides + 12, curY + 21);
            expCtx.fillStyle = '#1e3a8a';
            expCtx.fillText((tipo === 'pie' ? 'Fluxo Total Auditado: ' : 'Total Comparado: ') + Number(totalGrupoPax).toLocaleString('pt-BR') + ' pass.', padSides + 155, curY + 21);
            expCtx.fillStyle = '#059669';
            expCtx.fillText('↑ Emb: ' + Number(totalGrupoEmb).toLocaleString('pt-BR') + ' pass.', padSides + 440, curY + 21);
            expCtx.fillStyle = '#e11d48';
            expCtx.fillText('↓ Des: ' + Number(totalGrupoDes).toLocaleString('pt-BR') + ' pass.', padSides + 660, curY + 21);
            curY += 48;

            expCtx.font = 'bold 12px Inter, sans-serif'; expCtx.fillStyle = '#0f172a';
            expCtx.fillText(tipo === 'pie' ? 'Legenda e Proporção:' : 'Legenda por Linha:', padSides, curY);
            curY += 18;
            legendItems.forEach(item => {
                expCtx.beginPath(); expCtx.arc(padSides + 6, curY - 4, 5, 0, 2 * Math.PI); expCtx.fillStyle = item.color; expCtx.fill();
                expCtx.font = 'bold 11px monospace'; expCtx.fillStyle = '#0f172a'; expCtx.textAlign = 'left';
                expCtx.fillText(item.title, padSides + 18, curY);
                const tWidth = expCtx.measureText(item.title).width;
                expCtx.font = 'bold 10.5px Inter, sans-serif'; expCtx.fillStyle = '#1e3a8a';
                expCtx.fillText(' — ' + item.metric, padSides + 18 + tWidth, curY);
                curY += 22;
            });

            curY = Math.max(curY + 8, exportCanvas.height - 28);
            expCtx.font = '9.5px Inter, sans-serif'; expCtx.fillStyle = '#94a3b8'; expCtx.textAlign = 'left';
            expCtx.fillText('Exportado em ' + new Date().toLocaleString('pt-BR') + ' | Sistema contaBuzu', padSides, curY + 6);
            expCtx.textAlign = 'right'; expCtx.font = 'bold 9.5px Inter, sans-serif'; expCtx.fillStyle = '#475569';
            expCtx.fillText('Glossário: pass. = passageiros | emb. = embarques | des. = desembarques | ocup. = ocupação média (%)', exportCanvas.width - padSides, curY + 6);

            const dataUrl = exportCanvas.toDataURL(format === 'jpeg' ? 'image/jpeg' : 'image/png', 0.95);
            const a = document.createElement('a');
            a.href = dataUrl;
            a.download = 'grafico_' + tipo + '_' + new Date().toISOString().slice(0, 10) + '.' + (format === 'jpeg' ? 'jpg' : 'png');
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        }

        function exportChartToPDF() {
            if (!cbChartGenerated || !cbChartInstance) { alert('Clique em "Gerar Gráfico" antes de exportar.'); return; }
            const canvas = document.getElementById('cbDashboardCanvas');
            if (!canvas) { alert('Gráfico não encontrado para exportação.'); return; }
            const menu = document.getElementById('export-menu-graficos');
            if (menu) menu.style.display = 'none';
            if (!window.jspdf || !window.jspdf.jsPDF) { alert('Biblioteca jsPDF não disponível no momento.'); return; }

            try {
                const { jsPDF } = window.jspdf;
                const doc = new jsPDF({ orientation: 'landscape', unit: 'pt', format: 'a4' });
                const pageWidth = doc.internal.pageSize.getWidth();
                const pageHeight = doc.internal.pageSize.getHeight();
                const tipo = currentChartType || 'grafico';

                doc.setFillColor(15, 23, 42);
                doc.rect(0, 0, pageWidth, 52, 'F');
                doc.setFont('helvetica', 'bold'); doc.setFontSize(14); doc.setTextColor(255, 255, 255);
                doc.text('contaBuzu — Relatório de Análise Gráfica Operacional', 30, 26);
                doc.setFont('helvetica', 'normal'); doc.setFontSize(9); doc.setTextColor(203, 213, 225);
                doc.text((cbDashChartData && cbDashChartData.periodoTexto) ? cbDashChartData.periodoTexto : 'Período auditado', 30, 42);
                doc.setFontSize(8.5);
                doc.text('Emitido em: ' + new Date().toLocaleString('pt-BR'), pageWidth - 30, 26, { align: 'right' });

                const tempCanvas = document.createElement('canvas');
                tempCanvas.width = canvas.width; tempCanvas.height = canvas.height;
                const tempCtx = tempCanvas.getContext('2d');
                tempCtx.fillStyle = '#ffffff'; tempCtx.fillRect(0, 0, tempCanvas.width, tempCanvas.height);
                tempCtx.drawImage(canvas, 0, 0);
                const imgData = tempCanvas.toDataURL('image/png');

                const maxImgWidth = pageWidth - 60, maxImgHeight = 250;
                let imgWidth = maxImgWidth, imgHeight = (canvas.height / canvas.width) * imgWidth;
                if (imgHeight > maxImgHeight) { imgHeight = maxImgHeight; imgWidth = (canvas.width / canvas.height) * imgHeight; }
                const imgX = (pageWidth - imgWidth) / 2, imgY = 60;
                doc.addImage(imgData, 'PNG', imgX, imgY, imgWidth, imgHeight);

                const tableY = imgY + imgHeight + 10;
                let head = [], body = [], foot = [];
                if (tipo === 'pie') {
                    const emb = (cbDashChartData && cbDashChartData.embarques) ? parseInt(cbDashChartData.embarques, 10) : 0;
                    const des = (cbDashChartData && cbDashChartData.desembarques) ? parseInt(cbDashChartData.desembarques, 10) : 0;
                    const tot = emb + des, linhaNome = (cbDashChartData && cbDashChartData.linhaFiltroNome) ? cbDashChartData.linhaFiltroNome : 'Todas as Linhas', diff = emb - des;
                    head = [['Linha Analisada', 'Métrica de Fluxo', 'Quantidade (pass.)', 'Proporção (%)', 'Saldo Líquido']];
                    body = [
                        [linhaNome, 'Embarques (Subida)', Number(emb).toLocaleString('pt-BR') + ' pass.', (tot > 0 ? ((emb/tot)*100).toFixed(1) + '%' : '0%'), '—'],
                        [linhaNome, 'Desembarques (Descida)', Number(des).toLocaleString('pt-BR') + ' pass.', (tot > 0 ? ((des/tot)*100).toFixed(1) + '%' : '0%'), '—']
                    ];
                    foot = [['TOTAL GERAL AUDITADO', 'Fluxo Total', Number(tot).toLocaleString('pt-BR') + ' pass.', '100%', (diff > 0 ? '+' : '') + Number(diff).toLocaleString('pt-BR') + ' pass.']];
                } else if (tipo === 'bar') {
                    const labels = (cbDashChartData.linhas && cbDashChartData.linhas.fullLabels) || [], pax = (cbDashChartData.linhas && cbDashChartData.linhas.passageiros) || [], ocups = (cbDashChartData.linhas && cbDashChartData.linhas.ocupacao) || [], embs = (cbDashChartData.linhas && cbDashChartData.linhas.embarques) || [], dess = (cbDashChartData.linhas && cbDashChartData.linhas.desembarques) || [];
                    const totPax = pax.reduce((a, b) => a + b, 0), totEmb = embs.reduce((a, b) => a + b, 0), totDes = dess.reduce((a, b) => a + b, 0);
                    const avgOcup = ocups.length > 0 ? (ocups.reduce((a, b) => a + b, 0) / ocups.length).toFixed(1) : 0;
                    head = [['Linha de Ônibus', 'Ocupação Média (%)', 'Total Passageiros (pass.)', 'Embarques (emb.)', 'Desembarques (des.)']];
                    labels.forEach((lbl, i) => {
                        body.push([lbl, ((ocups[i] !== undefined) ? ocups[i] : 0) + '% ocup.', Number(pax[i] || 0).toLocaleString('pt-BR') + ' pass.', Number(embs[i] || 0).toLocaleString('pt-BR'), Number(dess[i] || 0).toLocaleString('pt-BR')]);
                    });
                    foot = [['TOTAL / MÉDIA DO GRUPO', avgOcup + '% (média)', Number(totPax).toLocaleString('pt-BR') + ' pass.', Number(totEmb).toLocaleString('pt-BR'), Number(totDes).toLocaleString('pt-BR')]];
                } else if (tipo === 'line') {
                    const lineDatasets = (cbDashChartData.horas && cbDashChartData.horas.linhasDatasets) || [], horasLabels = (cbDashChartData.horas && cbDashChartData.horas.labels) || [];
                    let totPax = 0, totEmb = 0, totDes = 0, somaOcup = 0, countLinhas = 0;
                    head = [['Linha de Ônibus', 'Ocupação Média (%)', 'Pico de Ocupação', 'Total Passageiros', 'Embarques', 'Desembarques']];
                    lineDatasets.forEach(ld => {
                        const p = ld.totalPassageiros || (ld.passageiros ? ld.passageiros.reduce((a, b) => a + b, 0) : 0);
                        const embSum = (ld.embarques || []).reduce((a, b) => a + b, 0), desSum = (ld.desembarques || []).reduce((a, b) => a + b, 0), avgOcupLinha = (ld.ocupacaoMedia !== undefined) ? ld.ocupacaoMedia : 0;
                        totPax += p; totEmb += embSum; totDes += desSum; somaOcup += avgOcupLinha; countLinhas++;
                        let maxVal = 0, picoHora = '—';
                        if (ld.ocupacao && ld.ocupacao.length > 0) ld.ocupacao.forEach((val, hIdx) => { if (val > maxVal) { maxVal = val; picoHora = horasLabels[hIdx] || '—'; } });
                        body.push([ld.label || ld.numero || 'Linha', avgOcupLinha + '% ocup.', picoHora + ' (' + maxVal + '% ocup.)', Number(p).toLocaleString('pt-BR') + ' pass.', Number(embSum).toLocaleString('pt-BR'), Number(desSum).toLocaleString('pt-BR')]);
                    });
                    const avgTotalOcup = countLinhas > 0 ? (somaOcup / countLinhas).toFixed(1) : 0;
                    foot = [['TOTAL GERAL', avgTotalOcup + '% (média)', '—', Number(totPax).toLocaleString('pt-BR') + ' pass.', Number(totEmb).toLocaleString('pt-BR'), Number(totDes).toLocaleString('pt-BR')]];
                }

                if (typeof doc.autoTable === 'function' && head.length > 0) {
                    doc.autoTable({
                        startY: tableY,
                        head: head,
                        body: body,
                        foot: foot,
                        theme: 'grid',
                        styles: { fontSize: 8.5, cellPadding: 5 },
                        headStyles: { fillColor: [30, 58, 138], textColor: [255, 255, 255], fontStyle: 'bold' },
                        footStyles: { fillColor: [241, 245, 249], textColor: [15, 23, 42], fontStyle: 'bold' },
                        margin: { left: 30, right: 30 }
                    });
                }

                doc.setFontSize(8);
                doc.setTextColor(100, 116, 139);
                doc.text('Glossário: pass. = passageiros | emb. = embarques | des. = desembarques | ocup. = ocupação média (%)', 30, pageHeight - 18);
                doc.save('grafico_' + tipo + '_' + new Date().toISOString().slice(0, 10) + '.pdf');
            } catch (err) {
                console.error('Erro ao exportar PDF do gráfico:', err);
                alert('Erro ao gerar o PDF do gráfico.');
            }
        }

        function submitAlterarLinhaVeiculo(e) {
            if (e) e.preventDefault();
            const idLinha = document.getElementById('editIdLinha') ? document.getElementById('editIdLinha').value : '';
            const idVeiculo = document.getElementById('editIdVeiculo') ? document.getElementById('editIdVeiculo').value : '';
            const editTurno = document.getElementById('editTurno');
            const turnoVal = editTurno ? editTurno.value : '';
            const editTempo = document.getElementById('editCondTempo');
            const tempoVal = editTempo ? editTempo.value : '';

            if (!idLinha || !idVeiculo) {
                alert('Por favor, selecione a linha e o veículo.');
                return;
            }

            const formData = new FormData();
            formData.append('action', 'alterar_linha_veiculo');
            formData.append('idContagem', activeContagemId);
            formData.append('novaLinha', idLinha);
            formData.append('idLinha', idLinha);
            formData.append('novoVeiculo', idVeiculo);
            formData.append('idVeiculo', idVeiculo);
            if (turnoVal) { formData.append('novoTurno', turnoVal); formData.append('turno', turnoVal); }
            if (tempoVal) { formData.append('novoTempo', tempoVal); formData.append('condTempo', tempoVal); }
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    const linhaEl = document.getElementById('session-linha-text');
                    const veiculoEl = document.getElementById('session-veiculo-text');
                    const turnoEl = document.getElementById('session-turno-text');
                    const tempoEl = document.getElementById('session-tempo-text');
                    if (linhaEl && (data.linhaText || data.linhaNumero)) linhaEl.textContent = data.linhaText || data.linhaNumero;
                    if (veiculoEl && data.veiculoText) veiculoEl.textContent = data.veiculoText;
                    if (turnoEl && (data.turnoText || data.turno)) turnoEl.textContent = data.turnoText || data.turno;
                    if (tempoEl && data.condTempo) tempoEl.textContent = data.condTempo;
                    closeAlterarLinhaVeiculoModal();
                } else {
                    alert(data.message || 'Erro ao alterar dados da sessão.');
                }
            })
            .catch(err => console.error('Erro ao alterar dados da sessão:', err));
        }

        // 4. INCREMENTO / SUBSTITUIÇÃO DE CONTAGEM VIA AJAX
        function sendIncrement(qtd, modo, btnEl) {
            if (!activeContagemId) return;

            contagemNumeroSelecionado = true;

            const counterEl = document.getElementById('counterTotal');
            const percentEl = document.getElementById('counterTotalPercent');
            const numEl = document.getElementById('counterTotalNum');

            if (counterEl) {
                counterEl.classList.add('bounce');
                setTimeout(() => counterEl.classList.remove('bounce'), 200);
            }
            if (percentEl) {
                percentEl.classList.add('bounce');
                setTimeout(() => percentEl.classList.remove('bounce'), 200);
            }

            // Destaque visual imediato no botão percentual clicado
            if (btnEl && btnEl.classList.contains('btn-count-percent')) {
                document.querySelectorAll('.btn-count-percent').forEach(b => {
                    b.classList.remove('active-percent');
                    b.style.boxShadow = 'none';
                    b.style.transform = 'none';
                });
                btnEl.classList.add('active-percent');
                btnEl.style.boxShadow = '0 6px 16px rgba(0,0,0,0.15)';
                btnEl.style.transform = 'translateY(-2px) scale(1.03)';
            }

            const formData = new FormData();
            formData.append('action', 'incrementar');
            formData.append('idContagem', activeContagemId);
            formData.append('qtd', qtd);
            if (modo) {
                formData.append('modo', modo);
            } else if (activeTipoContagem === 'percentual') {
                formData.append('modo', 'substituir');
            }
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    contagemNumeroSelecionado = true;
                    if (counterEl) counterEl.textContent = data.total;
                    if (percentEl) percentEl.textContent = getPercentualLabel(data.total);
                    if (numEl) numEl.textContent = data.total;
                    if (data.logs) renderLogs(data.logs);
                }
            })
            .catch(err => console.error('Erro na contagem:', err));
        }

        // Zera a contagem quando o tipo de contagem é Quantidade
        function zerarContagemQuantidade(btnEl) {
            if (!activeContagemId) return;
            if (btnEl && typeof btnEl.blur === 'function') btnEl.blur();
            sendIncrement(0, 'substituir', btnEl);
            if (typeof showToastNotification === 'function') {
                showToastNotification('✓ Quantidade zerada (0 passageiros).', 2000);
            }
        }

        // 6. MODAL DE DETALHES/EXTRATO DO HISTÓRICO
        function openHistoryDetailsModal(idContagem) {
            document.getElementById('histDetailId').textContent = '#' + idContagem;
            document.getElementById('histModalContent').innerHTML = '<div style="text-align: center; padding: 30px; color: #64748b;">Carregando detalhes do extrato...</div>';
            document.getElementById('historyDetailsModal').classList.add('active');

            const formData = new FormData();
            formData.append('action', 'obter_detalhes_historico');
            formData.append('idContagem', idContagem);
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success && data.contagem) {
                    const c = data.contagem;
                    const regs = data.registros || [];

                    let statusBadge = c.status === 'concluida' 
                        ? '<span class="badge-status-concluida">✓ Concluída</span>' 
                        : '<span class="badge-status-andamento">⚡ Em Andamento</span>';

                    let linhaInfo = c.linhaNumero ? `${c.linhaNumero} - ${c.linhaDescricao}` : `Linha #${c.idLinha}`;
                    let veicInfo = c.veiculoPrefixo ? `Prefixo: ${c.veiculoPrefixo}` : `#${c.idVeiculo}`;

                    let html = `
                        <div class="session-info-grid" style="margin-bottom: 20px;">
                            <div class="session-info-item"><label>Linha</label><span>${escapeHtml(linhaInfo)}</span></div>
                            <div class="session-info-item"><label>Veículo</label><span>${escapeHtml(veicInfo)}</span></div>
                            <div class="session-info-item"><label>Local de Parada</label><span>${escapeHtml(c.nomeLocal || 'Local')}</span></div>
                            <div class="session-info-item"><label>Sentido (Viagem)</label><span style="color: #0054A6; font-weight: 700;">${(c.sentido && c.sentido.toLowerCase() === 'volta') ? '⬅️ Volta' : '➡️ Ida'}</span></div>
                            <div class="session-info-item">
                                <label>Turno</label>
                                <div style="display: inline-flex; align-items: center; position: relative; margin-top: 2px;">
                                    <select id="hist-turno-val-${c.idContagem}" onchange="salvarTurnoHistorico(${c.idContagem}, this.value)" style="appearance: none; -webkit-appearance: none; -moz-appearance: none; background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 4px 24px 4px 10px; font-weight: 700; font-size: 0.85rem; color: #000000; cursor: pointer; outline: none;">
                                        <option value="Matutino" ${(c.turno || 'Matutino') === 'Matutino' ? 'selected' : ''}>Matutino</option>
                                        <option value="Vespertino" ${c.turno === 'Vespertino' ? 'selected' : ''}>Vespertino</option>
                                        <option value="Noturno" ${c.turno === 'Noturno' ? 'selected' : ''}>Noturno</option>
                                    </select>
                                    <span style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); color: #0f172a; font-size: 0.78rem; pointer-events: none;">▾</span>
                                </div>
                            </div>
                            <div class="session-info-item"><label>Início / Fim</label><span>${c.inicioFmt}<br><small style="color:#64748b;">Fim: ${c.fimFmt || 'Em andamento'}</small></span></div>
                        </div>

                        <div style="background: linear-gradient(135deg, #0f172a, #1e293b); color: #fff; padding: 20px; border-radius: 14px; text-align: center; margin-bottom: 20px;">
                            <div style="font-size: 0.8rem; text-transform: uppercase; color: #94a3b8; font-weight: 600;">Total Final Acumulado</div>
                            <div style="font-size: 3.2rem; font-weight: 800; color: #ffffff;">${c.totalPassageiros}</div>
                            <div>${statusBadge}</div>
                        </div>

                        <h4 style="font-size: 1rem; font-weight: 700; color: #1e293b; margin-bottom: 12px;">Histórico de Todos os Lançamentos (${regs.length})</h4>
                        <div style="border: 1px solid #e2e8f0; border-radius: 10px;">
                            <table style="width: 100%; border-collapse: collapse; font-size: 0.86rem;">
                                <thead>
                                    <tr style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; color: #64748b;">
                                        <th style="padding: 10px;">Data/Hora</th>
                                        <th style="padding: 10px;">Operação</th>
                                        <th style="padding: 10px;">Quantidade</th>
                                        <th style="padding: 10px;">Observação / Justificativa</th>
                                    </tr>
                                </thead>
                                <tbody>
                    `;

                    if (regs.length === 0) {
                        html += `<tr><td colspan="4" style="padding: 20px; text-align: center; color: #94a3b8;">Nenhum lançamento registrado nesta sessão.</td></tr>`;
                    } else {
                        regs.forEach(r => {
                            const isSalvo = (parseFloat(r.quantidade) >= 0);
                            let badgeClass = 'badge-corr';
                            let badgeText = '- Correção';
                            if (isSalvo) {
                                badgeClass = 'badge-salvo';
                                badgeText = '💾 Salvo';
                            }

                            let qtyColor = '#dc2626';
                            let qtyText = r.quantidade;
                            if (isSalvo) {
                                qtyColor = '#2563eb';
                                qtyText = r.quantidade + ' pas.';
                            } else if (r.quantidade > 0) {
                                qtyColor = '#16a34a';
                                qtyText = '+' + r.quantidade;
                            }

                            const obs = r.justificativa ? escapeHtml(r.justificativa) : '<em style="color:#a1a1aa;">Contagem direta</em>';

                            html += `
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 10px; font-weight: 600; color: #475569;">${r.dataHoraFmt}</td>
                                    <td style="padding: 10px;"><span class="badge-reg ${badgeClass}">${badgeText}</span></td>
                                    <td style="padding: 10px; font-weight: 800; color: ${qtyColor};">${qtyText}</td>
                                    <td style="padding: 10px; color: #334155;">${obs}</td>
                                </tr>
                            `;
                        });
                    }

                    html += `
                                </tbody>
                            </table>
                        </div>
                    `;

                    document.getElementById('histModalContent').innerHTML = html;
                } else {
                    document.getElementById('histModalContent').innerHTML = `<div style="text-align: center; padding: 30px; color: #dc2626;">${data.message || 'Erro ao carregar.'}</div>`;
                }
            })
            .catch(err => {
                document.getElementById('histModalContent').innerHTML = `<div style="text-align: center; padding: 30px; color: #dc2626;">Erro de conexão ao carregar extrato.</div>`;
            });
        }

        function quickEditTurnoHistorico(idContagem, currentTurno) {
            const container = document.getElementById('hist-turno-val-' + idContagem);
            if (!container) return;
            const cur = (currentTurno || 'Matutino').toLowerCase();
            container.innerHTML = `
                <div style="display: inline-flex; align-items: center; gap: 6px; margin-top: 4px;">
                    <select id="sel-hist-turno-${idContagem}" onchange="salvarTurnoHistorico(${idContagem}, this.value)" style="padding: 4px 8px; border-radius: 8px; border: 1.5px solid #cbd5e1; font-weight: 700; font-size: 0.82rem; outline: none; background: #ffffff; color: #000000; cursor: pointer;">
                        <option value="Matutino" ${cur === 'matutino' ? 'selected' : ''}>Matutino</option>
                        <option value="Vespertino" ${cur === 'vespertino' ? 'selected' : ''}>Vespertino</option>
                        <option value="Noturno" ${cur === 'noturno' ? 'selected' : ''}>Noturno</option>
                    </select>
                    <button type="button" onclick="cancelarEditTurnoHistorico(${idContagem}, '${escapeHtml(currentTurno)}')" style="background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 6px; font-size: 0.72rem; cursor: pointer; color: #000000;" title="Cancelar">x</button>
                </div>
            `;
        }

        function cancelarEditTurnoHistorico(idContagem, originalTurno) {
            const container = document.getElementById('hist-turno-val-' + idContagem);
            if (container) container.textContent = originalTurno;
        }

        function salvarTurnoHistorico(idContagem, novoTurno) {
            const container = document.getElementById('hist-turno-val-' + idContagem);
            const isSelect = container && container.tagName === 'SELECT';
            if (container && !isSelect) {
                container.innerHTML = `<span style="color: #2563eb; font-size: 0.8rem;">Salvando...</span>`;
            } else if (isSelect) {
                container.style.borderColor = '#2563eb';
            }

            const formData = new FormData();
            formData.append('action', 'alterar_turno_historico');
            formData.append('idContagem', idContagem);
            formData.append('turno', novoTurno);
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (container && !isSelect) {
                        container.innerHTML = `<span style="color: #16a34a; font-weight: 800;">✓ ${escapeHtml(novoTurno)}</span>`;
                        setTimeout(() => {
                            if (container) container.textContent = novoTurno;
                        }, 1200);
                    } else if (isSelect) {
                        container.style.borderColor = '#16a34a';
                        setTimeout(() => {
                            if (container) container.style.borderColor = '#cbd5e1';
                        }, 1200);
                    }
                } else {
                    alert(data.message || 'Erro ao alterar turno.');
                    if (container && !isSelect) container.textContent = novoTurno;
                    if (isSelect) container.style.borderColor = '#cbd5e1';
                }
            })
            .catch(err => {
                alert('Erro de comunicação ao salvar o turno.');
                if (container && !isSelect) container.textContent = novoTurno;
                if (isSelect) container.style.borderColor = '#cbd5e1';
            });
        }

        function closeHistoryDetailsModal() {
            document.getElementById('historyDetailsModal').classList.remove('active');
        }

        // 7. RENDERIZAÇÃO DINÂMICA DA TABELA DE HISTÓRICO DA SESSÃO ATIVA
        function openExpandLogsModal() {
            document.getElementById('expandLogsModal').classList.add('active');
            const searchInput = document.getElementById('expandLogSearch');
            if (searchInput) {
                searchInput.value = '';
                filterExpandLogsTable('');
                searchInput.focus();
            }
        }

        function closeExpandLogsModal() {
            document.getElementById('expandLogsModal').classList.remove('active');
        }

        function filterExpandLogsTable(query) {
            const rawQuery = query ? query.trim().toLowerCase() : '';
            const rows = document.querySelectorAll('#expandLogsTableBody tr');

            rows.forEach(row => {
                if (row.cells.length <= 1) return;
                const text = row.textContent.toLowerCase();
                row.style.display = (rawQuery === '' || text.indexOf(rawQuery) !== -1) ? '' : 'none';
            });
        }

        function renderLogs(logs) {
            const tbody = document.getElementById('logsTableBody');
            const expandTbody = document.getElementById('expandLogsTableBody');
            window.registrosSessaoAtual = logs || [];

            if (!logs || logs.length === 0) {
                const emptyRow = `<tr><td colspan="5" style="padding: 24px; text-align: center; color: #94a3b8;">Nenhum registro efetuado ainda nesta sessão.</td></tr>`;
                if (tbody) tbody.innerHTML = emptyRow;
                if (expandTbody) expandTbody.innerHTML = emptyRow;
                return;
            }

            let htmlNormal = '';
            let htmlExpand = '';

            logs.forEach(reg => {
                const isSalvo = (parseFloat(reg.quantidade) >= 0);

                let qtyColor = '#dc2626';
                let qtyText = reg.quantidade;
                if (isSalvo) {
                    qtyColor = '#2563eb';
                    qtyText = (activeTipoContagem === 'percentual' || (typeof activeTipoContagem === 'string' && activeTipoContagem.includes('perc')))
                        ? (getPercentualLabel(reg.quantidade, reg.veiculoCapacidade) + ' (' + parseInt(reg.quantidade, 10) + ' pas.)')
                        : (reg.quantidade + ' pas.');
                } else if (reg.quantidade > 0) {
                    qtyColor = '#16a34a';
                    qtyText = '+' + reg.quantidade;
                }

                const isDetalheLongo = (isSalvo || (reg.justificativa && reg.justificativa.indexOf('Operação Salva.') === 0));
                const obsLimpa = isDetalheLongo
                    ? '<span style="color: #15803d; font-weight: 600;">✓ Contagem salva</span>'
                    : (reg.justificativa ? escapeHtml(reg.justificativa) : '<em style="color:#a1a1aa;">Contagem direta</em>');

                const veicNum = reg.veiculoPrefixo ? formatarNumeroVeiculo(reg.veiculoPrefixo) : (reg.veiculoPlaca || '');
                const veicNormal = veicNum 
                    ? `<span style="display: inline-flex; align-items: center; gap: 5px; background: #eff6ff; color: #1e40af; border: 1px solid #dbeafe; padding: 3px 8px; border-radius: 6px; font-size: 0.84rem; font-weight: 700;">🚌 ${escapeHtml(veicNum)}</span>`
                    : `<span style="color: #94a3b8; font-size: 0.82rem;">Não informado</span>`;

                const veicExpand = veicNum 
                    ? `<span style="display: inline-flex; align-items: center; gap: 6px; background: #eff6ff; color: #1e40af; border: 1px solid #dbeafe; padding: 4px 10px; border-radius: 6px; font-size: 0.88rem; font-weight: 700;">🚌 ${escapeHtml(veicNum)}</span>`
                    : `<span style="color: #94a3b8; font-size: 0.84rem;">Não informado</span>`;

                const idRegCont = parseInt(reg.idRegistro || reg.idContagem, 10) || 0;
                const obsUser = reg.observacao ? String(reg.observacao).trim() : '';
                const temObsUser = obsUser !== '';
                const obsStatus = reg.obs_status ? String(reg.obs_status).toLowerCase().trim() : '';
                const obsSinalColor = (obsStatus === 'aceita') ? '#22c55e' : '#ef4444';
                const obsSinalTitle = (obsStatus === 'aceita') ? 'Observação aceita' : (obsStatus === 'rejeitada' ? 'Observação recusada' : 'Observação aguardando decisão');
                const obsSinalHtml = temObsUser ? `<span class="obs-status-sinalizador" title="${escapeHtml(obsSinalTitle)}" style="width: 12px; height: 12px; border-radius: 50%; background: ${obsSinalColor}; display: inline-block; flex-shrink: 0; border: 2px solid #ffffff; box-shadow: 0 0 0 1px ${obsSinalColor};"></span>` : '';
                const obsBtnHtml = `
                    <div style="display: inline-flex; align-items: center; gap: 6px; justify-content: center;">
                        <button type="button"
                                class="btn-obs-sessao ${temObsUser ? 'has-obs' : ''}"
                                onclick="abrirModalObservacaoSessao(this)"
                                data-id="${idRegCont}"
                                data-obs="${escapeHtml(obsUser)}"
                                data-hora="${escapeHtml(reg.horaFormatada || '')}"
                                data-veiculo="${escapeHtml(veicNum || 'S/ Veículo')}"
                                title="${temObsUser ? ('Observação: ' + escapeHtml(obsUser)) : 'Adicionar observação a este registro'}"
                                style="background: ${temObsUser ? '#eff6ff' : '#f8fafc'}; color: ${temObsUser ? '#1d4ed8' : '#475569'}; border: 1.5px solid ${temObsUser ? '#93c5fd' : '#cbd5e1'}; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: all 0.2s;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 20h9"></path>
                                <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"></path>
                            </svg>
                            <span>${temObsUser ? 'Obs Salva ✎' : 'Observação'}</span>
                        </button>
                        ${obsSinalHtml}
                    </div>
                `;

                htmlNormal += `
                    <tr style="border-bottom: 1px solid #f1f5f9;" id="row-log-sessao-${idRegCont}">
                        <td style="padding: 12px; font-weight: 600; color: #475569;">${reg.horaFormatada || ''}</td>
                        <td style="padding: 12px;">${veicNormal}</td>
                        <td style="padding: 12px; font-weight: 800; font-size: 1.05rem; color: ${qtyColor};">${qtyText}</td>
                        <td style="padding: 12px; color: #334155;">${obsLimpa}</td>
                        <td style="padding: 12px; text-align: center;">${obsBtnHtml}</td>
                    </tr>
                `;

                htmlExpand += `
                    <tr style="border-bottom: 1px solid #f1f5f9;" id="row-expand-sessao-${idRegCont}">
                        <td style="padding: 14px 16px; font-weight: 600; color: #475569; white-space: nowrap;">${reg.horaFormatada || ''}</td>
                        <td style="padding: 14px 16px;">${veicExpand}</td>
                        <td style="padding: 14px 16px; font-weight: 800; font-size: 1.1rem; color: ${qtyColor};">${qtyText}</td>
                        <td style="padding: 14px 16px; color: #1e293b; line-height: 1.5; font-size: 0.92rem;">${obsLimpa}</td>
                        <td style="padding: 14px 16px; text-align: center;">${obsBtnHtml}</td>
                    </tr>
                `;
            });

            if (tbody) tbody.innerHTML = htmlNormal;
            if (expandTbody) expandTbody.innerHTML = htmlExpand;
        }

        function escapeHtml(text) {
            if (!text) return '';
            return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
        }

        // Valida se o prefixo do veículo pertence ao tipo de transporte (STCO: 2 ou 3; BRT: 4)
        function veiculoCorrespondeTipoTransporte(prefixo, tipoTransporte) {
            if (!tipoTransporte) return true;
            var tipo = String(tipoTransporte).toLowerCase().trim();
            var val = formatarNumeroVeiculo(prefixo);
            var digitos = String(val || '').replace(/\D/g, '');
            if (!digitos) return false;

            if (tipo === 'stco') {
                return (digitos.charAt(0) === '2' || digitos.charAt(0) === '3');
            }
            if (tipo === 'brt') {
                return (digitos.charAt(0) === '4');
            }
            return true;
        }

        function getTipoTransporteAtual() {
            if (typeof activeContagemId !== 'undefined' && activeContagemId > 0 && typeof window.activeTipoTransporte !== 'undefined' && window.activeTipoTransporte) {
                return window.activeTipoTransporte.toLowerCase().trim();
            }
            var inpGer = document.getElementById('gerente_input_tipoTransporte');
            var formGer = document.getElementById('form-criar-pesquisa-gerente');
            if (inpGer && inpGer.value && formGer && formGer.offsetParent !== null) {
                return inpGer.value.toLowerCase().trim();
            }
            var inp = document.getElementById('input_tipoTransporte');
            if (inp && inp.value) {
                return inp.value.toLowerCase().trim();
            }
            if (inpGer && inpGer.value) {
                return inpGer.value.toLowerCase().trim();
            }
            return '';
        }

        // Seleção de Chips Interativos do Painel de Contagem
        function selectChip(groupId, value, element, activeClass) {
            // Se tentar selecionar Quantidade mas a operação for Desembarque ou a pesquisa for exclusivamente percentual, impede a alteração
            if (groupId === 'tipoContagem' && value === 'quantidade') {
                if (window.cbPesquisaModoPercentualTravado) {
                    return;
                }
                var currentTipoOp = document.getElementById('input_tipoOperacao');
                if (currentTipoOp && currentTipoOp.value === 'desembarque') {
                    return;
                }
            }

            // Ao alterar tipo de transporte, remove veículos já selecionados que sejam incompatíveis
            if (groupId === 'tipoTransporte') {
                if (typeof veiculosSelecionadosState !== 'undefined' && veiculosSelecionadosState.length > 0) {
                    var totalAntes = veiculosSelecionadosState.length;
                    veiculosSelecionadosState = veiculosSelecionadosState.filter(function(v) {
                        return veiculoCorrespondeTipoTransporte(v.prefixo, value);
                    });
                    if (veiculosSelecionadosState.length !== totalAntes) {
                        if (typeof aplicarAlteracaoVeiculos === 'function') {
                            aplicarAlteracaoVeiculos('Veículos incompatíveis com ' + value.toUpperCase() + ' foram removidos da seleção.');
                        }
                    }
                }
            }

            // Permite desmarcar (toggle) o campo opcional sentido/viagem
            if (groupId === 'sentido') {
                var inputSentido = document.getElementById('input_sentido');
                if (element.classList.contains('active') || (inputSentido && inputSentido.value === value)) {
                    if (inputSentido) inputSentido.value = '';
                    element.classList.remove('active', 'chip-blue');
                    if (typeof atualizarBotaoIniciar === 'function') {
                        atualizarBotaoIniciar();
                    }
                    return;
                }
            }

            var input = document.getElementById('input_' + groupId);
            if (input) {
                input.value = value;
            }

            if (groupId === 'tipoOperacao') {
                var sentidoInput = document.getElementById('input_sentido');
                if (sentidoInput) {
                    if (value === 'ida') sentidoInput.value = 'Ida';
                    else if (value === 'volta') sentidoInput.value = 'Volta';
                }

                // Quando a pessoa clica em Desembarque: trava o Tipo de Contagem imediatamente em Porcentagem
                var chipPercentual = document.getElementById('chip-percentual');
                var chipQuantidade = document.getElementById('chip-quantidade');
                var inputTipoContagem = document.getElementById('input_tipoContagem');

                if (value === 'desembarque') {
                    if (inputTipoContagem) {
                        inputTipoContagem.value = 'percentual';
                    }
                    if (chipPercentual) {
                        chipPercentual.classList.add('active', 'chip-purple');
                    }
                    if (chipQuantidade) {
                        chipQuantidade.classList.remove('active', 'chip-purple');
                        chipQuantidade.disabled = true;
                        chipQuantidade.style.opacity = '0.45';
                        chipQuantidade.style.cursor = 'not-allowed';
                        chipQuantidade.title = 'Para desembarque, a contagem é travada automaticamente em porcentagem';
                    }
                } else {
                    // Libera a seleção de Tipo de Contagem quando for Embarque ou Ocupação (exceto se a pesquisa travar em percentual)
                    if (chipQuantidade && !window.cbPesquisaModoPercentualTravado) {
                        chipQuantidade.disabled = false;
                        chipQuantidade.style.opacity = '';
                        chipQuantidade.style.cursor = '';
                        chipQuantidade.title = '';
                    }
                }
            }

            var parent = element.parentElement;
            if (parent) {
                var chips = parent.querySelectorAll('.chip-btn');
                chips.forEach(function(c) {
                    c.classList.remove('active', 'chip-blue', 'chip-purple', 'chip-green', 'chip-navy');
                });
            }

            element.classList.add('active');
            if (activeClass) {
                element.classList.add(activeClass);
            }
            if (typeof atualizarBotaoIniciar === 'function') {
                atualizarBotaoIniciar();
            }
        }

        // ==========================================
        // GERENCIAMENTO DA SELEÇÃO DE VEÍCULOS (FRONT-END)
        // ==========================================
        var veiculosSelecionadosState = [];

        function selecionarModoVeiculo(modo) {
            var radioReg = document.getElementById('radio_modo_registrar');
            var radioNao = document.getElementById('radio_modo_nao_informado');
            var cardReg = document.getElementById('card-modo-registrar');
            var cardNao = document.getElementById('card-modo-nao-informado');
            var boxReg = document.getElementById('box-veiculo-registrar');
            var boxNao = document.getElementById('box-veiculo-nao-informado');

            if (modo === 'registrar') {
                var tipoAtual = getTipoTransporteAtual();
                if (!tipoAtual) {
                    alert('Por favor, selecione primeiro o Tipo de Transporte (ex: STCO ou BRT) antes de selecionar os veículos.');
                    var elTransp = document.getElementById('chip-transp-stco') || document.getElementById('gerente-chip-transp-stco');
                    if (elTransp) elTransp.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }

                if (radioReg) radioReg.checked = true;
                if (radioNao) radioNao.checked = false;
                if (cardReg) {
                    cardReg.style.borderColor = '#2563eb';
                    cardReg.style.background = '#eff6ff';
                }
                if (cardNao) {
                    cardNao.style.borderColor = '#cbd5e1';
                    cardNao.style.background = '#ffffff';
                }
                if (boxReg) boxReg.style.display = 'block';
                if (boxNao) boxNao.style.display = 'none';

                // Abre o modal ("quadrado") para pesquisar e salvar veículos
                openModalVeiculos();
            } else {
                if (radioReg) radioReg.checked = false;
                if (radioNao) radioNao.checked = true;
                if (cardReg) {
                    cardReg.style.borderColor = '#cbd5e1';
                    cardReg.style.background = '#ffffff';
                }
                if (cardNao) {
                    cardNao.style.borderColor = '#2563eb';
                    cardNao.style.background = '#eff6ff';
                }
                if (boxReg) boxReg.style.display = 'none';
                if (boxNao) boxNao.style.display = 'block';

                // Limpa seleções ativas
                veiculosSelecionadosState = [];
                renderVeiculosChips();
                atualizarInputsVeiculos();
            }
            if (typeof atualizarBotaoIniciar === 'function') {
                atualizarBotaoIniciar();
            }
        }

        var veiculoCandidatoSelecionado = null;

        function aplicarAlteracaoVeiculos(toastMsg) {
            renderVeiculosChips();
            atualizarInputsVeiculos();
            atualizarPainelLateralSelecionados();
            atualizarContadorModal();
            sincronizarStatusVeiculosModal();

            if (typeof activeContagemId !== 'undefined' && activeContagemId > 0) {
                persistirVeiculosSessaoAtiva();
            }
            if (typeof atualizarBotaoIniciar === 'function') {
                atualizarBotaoIniciar();
            }
            if (toastMsg) {
                showToastNotification(toastMsg, 2200);
            }
        }

        function openModalVeiculos() {
            var tipoTransp = getTipoTransporteAtual();
            if (!tipoTransp) {
                alert('Por favor, selecione primeiro o Tipo de Transporte (ex: STCO ou BRT) antes de selecionar os veículos.');
                var elTransp = document.getElementById('chip-transp-stco') || document.getElementById('gerente-chip-transp-stco');
                if (elTransp) elTransp.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }

            var modal = document.getElementById('modalSelecaoVeiculos');
            if (modal) {
                modal.classList.add('active');
                modal.style.display = 'flex';
                document.documentElement.classList.add('modal-veiculos-open');
                document.body.classList.add('modal-veiculos-open');
                veiculoCandidatoSelecionado = null;

                var info = document.getElementById('info-veiculo-escolhido');
                if (info) {
                    var regraTexto = '';
                    if (tipoTransp === 'stco') regraTexto = ' (STCO: prefixos com 2 ou 3)';
                    else if (tipoTransp === 'brt') regraTexto = ' (BRT: prefixos com 4)';
                    info.innerHTML = 'Escolha um veículo acima para salvar automaticamente na fila' + regraTexto;
                }
                var inputBusca = document.getElementById('inputBuscaVeiculoModal');
                if (inputBusca) {
                    inputBusca.value = '';
                    filtrarVeiculosModal('');
                    setTimeout(function() { inputBusca.focus(); }, 120);

                    if (!inputBusca.dataset.hasEnterHandler) {
                        inputBusca.dataset.hasEnterHandler = 'true';
                        inputBusca.addEventListener('keydown', function(e) {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                if (veiculoCandidatoSelecionado && veiculoCandidatoSelecionado.id) {
                                    adicionarESalvarVeiculoModal(veiculoCandidatoSelecionado);
                                    return;
                                }
                                var primeiroVisivel = document.querySelector('#lista-veiculos-modal .item-veiculo-modal:not([style*="display: none"])');
                                if (primeiroVisivel) {
                                    adicionarESalvarVeiculoModal(primeiroVisivel);
                                } else {
                                    var termoDigitos = (inputBusca.value || '').replace(/\D/g, '');
                                    if (!termoDigitos) {
                                        showToastNotification('⚠️ Digite os números do prefixo do veículo primeiro.');
                                    } else {
                                        showToastNotification('⚠️ Nenhum veículo encontrado com prefixo "' + termoDigitos + '".');
                                    }
                                }
                            } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                                var visiveis = Array.from(document.querySelectorAll('#lista-veiculos-modal .item-veiculo-modal:not([style*="display: none"])'));
                                if (visiveis.length > 0) {
                                    e.preventDefault();
                                    var idxAtual = visiveis.findIndex(function(it) {
                                        return veiculoCandidatoSelecionado && String(it.getAttribute('data-id')) === String(veiculoCandidatoSelecionado.id);
                                    });
                                    var novoIdx = (e.key === 'ArrowDown')
                                        ? (idxAtual + 1) % visiveis.length
                                        : (idxAtual - 1 + visiveis.length) % visiveis.length;
                                    selecionarVeiculoCandidato(visiveis[novoIdx]);
                                    visiveis[novoIdx].scrollIntoView({ block: 'nearest' });
                                }
                            }
                        });
                    }
                }
                sincronizarStatusVeiculosModal();
                atualizarPainelLateralSelecionados();
                atualizarContadorModal();
            }
        }

        function closeModalVeiculos() {
            var modal = document.getElementById('modalSelecaoVeiculos');
            if (modal) {
                modal.classList.remove('active');
                modal.style.display = 'none';
            }
            document.documentElement.classList.remove('modal-veiculos-open');
            document.body.classList.remove('modal-veiculos-open');
        }

        // Filtra os veículos no modal utilizando EXCLUSIVAMENTE os números do prefixo
        function filtrarVeiculosModal(termo) {
            var termoDigitos = String(termo || '').replace(/\D/g, '');
            var avisoDigite = document.getElementById('aviso-veiculos-digite');
            var avisoNenhum = document.getElementById('aviso-veiculos-nenhum');
            var items = document.querySelectorAll('#lista-veiculos-modal .item-veiculo-modal');
            var tipoTransp = getTipoTransporteAtual();

            // Se o usuário não digitou números, oculta todos e exibe aviso
            if (!termoDigitos || termoDigitos.length === 0) {
                items.forEach(function(item) {
                    item.style.display = 'none';
                });
                if (avisoDigite) {
                    var extraAviso = '';
                    if (tipoTransp === 'stco') extraAviso = ' (STCO: prefixos com 2 ou 3)';
                    else if (tipoTransp === 'brt') extraAviso = ' (BRT: prefixos com 4)';
                    var pAviso = avisoDigite.querySelector('p');
                    if (pAviso) pAviso.textContent = 'Digite os números do prefixo para pesquisar e clicar no veículo' + extraAviso + '.';
                    avisoDigite.style.display = 'block';
                }
                if (avisoNenhum) avisoNenhum.style.display = 'none';
                veiculoCandidatoSelecionado = null;
                var infoV = document.getElementById('info-veiculo-escolhido');
                if (infoV) infoV.innerHTML = 'Escolha um veículo acima para salvar automaticamente na fila';
                return;
            }

            if (avisoDigite) avisoDigite.style.display = 'none';

            var visiveis = 0;
            var itensCorrespondentes = [];

            items.forEach(function(item) {
                var prefDigitos = String(item.getAttribute('data-prefixo-digitos') || '').replace(/\D/g, '');
                if (!prefDigitos) return;

                // REGRA: Exclusão estrita por Tipo de Transporte (STCO: inicia com 2 ou 3; BRT: inicia com 4)
                if (!veiculoCorrespondeTipoTransporte(prefDigitos, tipoTransp)) {
                    item.style.display = 'none';
                    return;
                }

                var pNum = parseInt(prefDigitos, 10);

                var score = 999999;
                if (prefDigitos === termoDigitos) {
                    score = 0;
                } else if (prefDigitos.indexOf(termoDigitos) === 0) {
                    score = 10 + (prefDigitos.length - termoDigitos.length);
                } else if (prefDigitos.indexOf(termoDigitos) > 0) {
                    score = 100 + prefDigitos.indexOf(termoDigitos);
                }

                if (score < 999999) {
                    itensCorrespondentes.push({
                        elem: item,
                        score: score,
                        pNum: !isNaN(pNum) ? pNum : 0
                    });
                } else {
                    item.style.display = 'none';
                }
            });

            itensCorrespondentes.sort(function(a, b) {
                if (a.score !== b.score) return a.score - b.score;
                return a.pNum - b.pNum;
            });

            var containerLista = document.getElementById('lista-veiculos-modal');
            var primeiroVisivel = null;

            itensCorrespondentes.forEach(function(obj, idx) {
                obj.elem.style.display = 'flex';
                if (containerLista) {
                    containerLista.appendChild(obj.elem);
                }
                visiveis++;
                if (idx === 0) {
                    primeiroVisivel = obj.elem;
                }
            });

            if (avisoNenhum) {
                if (visiveis === 0) {
                    var regraAviso = '';
                    if (tipoTransp === 'stco') regraAviso = ' (Para STCO, apenas veículos com prefixos iniciando em 2 ou 3).';
                    else if (tipoTransp === 'brt') regraAviso = ' (Para BRT, apenas veículos com prefixos iniciando em 4).';
                    avisoNenhum.innerHTML = 'Nenhum veículo encontrado com os números "<strong>' + escapeHtml(termoDigitos) + '</strong>" no prefixo' + regraAviso;
                    avisoNenhum.style.display = 'block';
                    veiculoCandidatoSelecionado = null;
                } else {
                    avisoNenhum.style.display = 'none';
                }
            }

            if (primeiroVisivel) {
                selecionarVeiculoCandidato(primeiroVisivel);
            }
        }

        function formatarNumeroVeiculo(val) {
            if (!val) return '';
            var s = String(val).trim();
            var limpo = s.replace(/^prefixo[:\s-]*/i, '').trim();
            return limpo !== '' ? limpo : s;
        }

        function selecionarVeiculoCandidato(elem) {
            if (!elem) return;
            var id = elem.getAttribute('data-id');
            var prefixo = elem.getAttribute('data-prefixo');
            var placa = elem.getAttribute('data-placa');

            veiculoCandidatoSelecionado = {
                id: id,
                prefixo: prefixo,
                placa: placa
            };

            document.querySelectorAll('#lista-veiculos-modal .item-veiculo-modal').forEach(function(item) {
                var itemId = String(item.getAttribute('data-id'));
                var estaNaFila = veiculosSelecionadosState.some(function(v) { return String(v.id) === itemId; });
                if (!estaNaFila) {
                    item.style.borderColor = '#e2e8f0';
                    item.style.background = '#ffffff';
                }
            });

            var radio = elem.querySelector('.radio-veiculo-modal');
            if (radio) {
                radio.checked = true;
            }
            elem.style.borderColor = '#2563eb';
            elem.style.background = '#eff6ff';
        }

        // Escolhe e já salva automaticamente na fila lateral e no estado ativo
        function adicionarESalvarVeiculoModal(elemOrObj) {
            if (!elemOrObj) return;
            var veiculo = (elemOrObj.getAttribute)
                ? {
                    id: elemOrObj.getAttribute('data-id'),
                    prefixo: elemOrObj.getAttribute('data-prefixo'),
                    placa: elemOrObj.getAttribute('data-placa') || ''
                }
                : elemOrObj;

            if (!veiculo || !veiculo.id) return;
            var numFmt = formatarNumeroVeiculo(veiculo.prefixo);
            var tipoTransp = getTipoTransporteAtual();

            if (!veiculoCorrespondeTipoTransporte(veiculo.prefixo, tipoTransp)) {
                var regraMsg = tipoTransp === 'stco' ? 'prefixos com 2 ou 3' : (tipoTransp === 'brt' ? 'prefixos com 4' : '');
                showToastNotification('⚠️ Veículo ' + numFmt + ' não permitido para ' + tipoTransp.toUpperCase() + ' (' + regraMsg + ').', 2800);
                return;
            }

            var jaExiste = veiculosSelecionadosState.some(function(v) {
                return String(v.id) === String(veiculo.id);
            });

            if (jaExiste) {
                showToastNotification('⚠️ O veículo ' + numFmt + ' já está salvo na fila!', 2200);
                return;
            }

            veiculosSelecionadosState.push({
                id: String(veiculo.id),
                prefixo: String(veiculo.prefixo),
                placa: String(veiculo.placa || '')
            });

            aplicarAlteracaoVeiculos('✓ Veículo ' + numFmt + ' salvo na fila!');

            var inputBusca = document.getElementById('inputBuscaVeiculoModal');
            if (inputBusca) {
                inputBusca.value = '';
                filtrarVeiculosModal('');
                setTimeout(function() { inputBusca.focus(); }, 80);
            }
            veiculoCandidatoSelecionado = null;
            var info = document.getElementById('info-veiculo-escolhido');
            if (info) {
                info.innerHTML = '✓ <strong style="color: #15803d;">' + escapeHtml(numFmt) + '</strong> salvo! Continue escolhendo ou clique em Sair para fechar.';
            }
        }

        function persistirVeiculosSessaoAtiva() {
            if (typeof activeContagemId === 'undefined' || activeContagemId <= 0) return;
            const ids = veiculosSelecionadosState.map(function(v) { return v.id; }).join(',');
            const formData = new FormData();
            formData.append('action', 'atualizar_veiculos_sessao');
            formData.append('idContagem', activeContagemId);
            formData.append('veiculosSelecionados', ids);
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    renderGridOnibusSessao(data.veiculos || []);
                }
            })
            .catch(err => console.error('Erro ao persistir veículos da contagem:', err));
        }

        function sincronizarStatusVeiculosModal() {
            var idsSalvos = veiculosSelecionadosState.map(function(v) { return String(v.id); });
            document.querySelectorAll('#lista-veiculos-modal .item-veiculo-modal').forEach(function(item) {
                var id = String(item.getAttribute('data-id'));
                var badge = item.querySelector('.badge-veiculo-checked');
                var radio = item.querySelector('.radio-veiculo-modal');
                if (idsSalvos.indexOf(id) !== -1) {
                    if (badge) badge.style.display = 'inline-block';
                    if (radio) radio.checked = true;
                    item.style.borderColor = '#86efac';
                    item.style.background = '#f0fdf4';
                } else {
                    if (badge) badge.style.display = 'none';
                    if (radio) radio.checked = false;
                    item.style.borderColor = '#e2e8f0';
                    item.style.background = '#ffffff';
                }
            });
        }

        function atualizarContadorModal() {
            var txt = document.getElementById('txt-modal-veiculos-selecionados');
            if (txt) {
                txt.textContent = veiculosSelecionadosState.length + ' salvo(s)';
            }
            var badgeLateral = document.getElementById('badge-lateral-qtd');
            if (badgeLateral) {
                badgeLateral.textContent = veiculosSelecionadosState.length;
            }
        }

        function atualizarPainelLateralSelecionados() {
            var container = document.getElementById('lista-veiculos-selecionados-lateral');
            var badgeQtd = document.getElementById('badge-lateral-qtd');
            if (badgeQtd) badgeQtd.textContent = veiculosSelecionadosState.length;
            if (!container) return;

            if (veiculosSelecionadosState.length === 0) {
                container.innerHTML = '<div id="vazio-lateral-hint" style="text-align: center; padding: 35px 15px; color: #94a3b8; font-size: 0.84rem;">' +
                    '<div style="font-size: 2.2rem; margin-bottom: 8px; opacity: 0.6;">📋</div>' +
                    '<strong style="color: #64748b;">Nenhum veículo na fila</strong>' +
                    '<p style="margin: 6px 0 0; font-size: 0.78rem; color: #94a3b8; line-height: 1.4;">Pesquise e clique no veículo ao lado para salvá-lo automaticamente aqui.</p>' +
                    '</div>';
                return;
            }

            var html = '';
            veiculosSelecionadosState.forEach(function(v) {
                var id = v.id;
                var prefixo = v.prefixo || id;
                var numFmt = formatarNumeroVeiculo(prefixo);
                var placa = v.placa || '';

                html += '<div style="display: flex; align-items: center; justify-content: space-between; padding: 9px 12px; background: #ffffff; border: 1.5px solid #bfdbfe; border-left: 4px solid #2563eb; border-radius: 8px; box-shadow: 0 1px 3px rgba(37,99,235,0.06); transition: all 0.15s;">';
                html += '  <div style="display: flex; align-items: center; gap: 8px; min-width: 0;">';
                html += '    <span style="font-size: 1.1rem; line-height: 1;">🚌</span>';
                html += '    <div style="min-width: 0;">';
                html += '      <div style="font-weight: 700; font-size: 0.88rem; color: #1e3a8a; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">' + escapeHtml(numFmt) + '</div>';
                if (placa) {
                    html += '  <div style="font-size: 0.75rem; color: #64748b;">Placa: ' + escapeHtml(placa) + '</div>';
                }
                html += '    </div>';
                html += '  </div>';
                html += '  <button type="button" onclick="removerVeiculoSelecionado(\'' + escapeHtml(id) + '\')" title="Remover da fila" style="background: none; border: none; color: #94a3b8; font-size: 1.3rem; cursor: pointer; padding: 2px 6px; line-height: 1; border-radius: 4px; transition: color 0.15s;" onmouseover="this.style.color=\'#dc2626\'" onmouseout="this.style.color=\'#94a3b8\'">&times;</button>';
                html += '</div>';
            });

            container.innerHTML = html;
        }

        function desmarcarTodosVeiculosModal(pedirConfirmacao) {
            if (veiculosSelecionadosState.length === 0) return;
            if (pedirConfirmacao && !confirm('Deseja limpar todos os veículos salvos da fila?')) {
                return;
            }
            veiculosSelecionadosState = [];
            aplicarAlteracaoVeiculos('Lista de veículos limpa.');
        }

        // Abre o modal para gerenciar os veículos selecionados da sessão ativa
        function openModalGerenciarVeiculosSessao() {
            const btns = document.querySelectorAll('#grid-onibus-registrados .btn-opcao-onibus');
            veiculosSelecionadosState = [];
            btns.forEach(btn => {
                const idV = btn.getAttribute('data-id-veiculo');
                if (idV) {
                    veiculosSelecionadosState.push({
                        id: idV,
                        prefixo: btn.getAttribute('data-prefixo') || '',
                        placa: btn.getAttribute('data-placa') || ''
                    });
                }
            });

            openModalVeiculos();
        }

        // Busca os veículos com prefixos mais próximos do termo digitado (EXCLUSIVAMENTE números do prefixo)
        function buscarPrefixosMaisProximos(termo, limite) {
            if (!limite) limite = 10;
            const frota = window.frotaVeiculosDisponiveis || [];
            const tDigits = String(termo || '').replace(/\D/g, '');

            if (!tDigits) return [];

            const idsRegistrados = [];
            document.querySelectorAll('#grid-onibus-registrados .btn-opcao-onibus').forEach(btn => {
                const id = parseInt(btn.getAttribute('data-id-veiculo'));
                if (id) idsRegistrados.push(id);
            });

            const resultados = [];
            const tipoTranspBusca = (typeof window.activeTipoTransporte !== 'undefined' && window.activeTipoTransporte) ? window.activeTipoTransporte : getTipoTransporteAtual();

            frota.forEach(v => {
                // REGRA OBRIGATÓRIA: Veículos atrelados ao Tipo de Transporte (STCO: 2 ou 3; BRT: 4)
                if (!veiculoCorrespondeTipoTransporte(v.prefixo, tipoTranspBusca)) {
                    return;
                }

                const pDigits = String(v.prefixo || '').replace(/\D/g, '');
                if (!pDigits) return;

                let score = 999999;

                // 1. Igualdade exata nos números do prefixo
                if (pDigits === tDigits) {
                    score = 0;
                }
                // 2. Prefixo começa com os números digitados (ex: digitou 10 -> prefixo 1001, 1023...)
                else if (pDigits.indexOf(tDigits) === 0) {
                    score = 10 + (pDigits.length - tDigits.length);
                }
                // 3. Prefixo contém a sequência de números digitada
                else if (pDigits.indexOf(tDigits) > 0) {
                    score = 100 + pDigits.indexOf(tDigits);
                }

                // SÓ inclui se contiver os dígitos do prefixo pesquisado
                if (score < 999999) {
                    const pNum = parseInt(pDigits, 10);
                    resultados.push({
                        veiculo: v,
                        score: score,
                        pNum: !isNaN(pNum) ? pNum : 0,
                        jaRegistrado: idsRegistrados.includes(parseInt(v.idVeiculo))
                    });
                }
            });

            resultados.sort((a, b) => {
                if (a.score !== b.score) return a.score - b.score;
                return a.pNum - b.pNum;
            });

            return resultados.slice(0, limite).map(r => ({
                idVeiculo: r.veiculo.idVeiculo,
                prefixo: r.veiculo.prefixo,
                placa: r.veiculo.placa,
                jaRegistrado: r.jaRegistrado
            }));
        }

        // Inicializa interatividade do browser de busca de ônibus
        function inicializarBrowserOnibusPainel() {
            const input = document.getElementById('input-busca-onibus-painel');
            const dropdown = document.getElementById('dropdown-sugestoes-onibus-painel');
            if (!input) return;

            let sugestoesAtuais = [];
            let indiceSelecionado = -1;

            function fecharDropdown() {
                if (dropdown) {
                    dropdown.style.display = 'none';
                    dropdown.innerHTML = '';
                }
                indiceSelecionado = -1;
            }

            function atualizarDestaqueSugestao(novoIdx) {
                if (!dropdown) return;
                indiceSelecionado = novoIdx;
                const itens = dropdown.querySelectorAll('.item-sugestao-painel');
                itens.forEach((el, idx) => {
                    if (idx === indiceSelecionado) {
                        el.style.background = '#eff6ff';
                        el.scrollIntoView({ block: 'nearest' });
                    } else {
                        el.style.background = '#ffffff';
                    }
                });
            }

            function renderizarDropdown(termo) {
                if (!dropdown) return;
                const digitos = String(termo || '').replace(/\D/g, '');

                if (!digitos) {
                    fecharDropdown();
                    return;
                }

                sugestoesAtuais = buscarPrefixosMaisProximos(digitos, 10);

                let html = '';
                const temExato = sugestoesAtuais.some(v => String(v.prefixo || '').replace(/\D/g, '') === digitos);

                if (sugestoesAtuais.length === 0) {
                    var tipoAtivo = (typeof window.activeTipoTransporte !== 'undefined' && window.activeTipoTransporte) ? window.activeTipoTransporte : getTipoTransporteAtual();
                    var tipoInfo = '';
                    if (tipoAtivo === 'stco') tipoInfo = ' (STCO: prefixos iniciando com 2 ou 3)';
                    else if (tipoAtivo === 'brt') tipoInfo = ' (BRT: prefixos iniciando com 4)';
                    html = '<div style="padding: 14px; text-align: center; color: #64748b; font-size: 0.88rem;">' +
                        'Nenhum veículo encontrado com este prefixo' + escapeHtml(tipoInfo) + '.' +
                    '</div>';
                    dropdown.innerHTML = html;
                    dropdown.style.display = 'block';
                    indiceSelecionado = -1;
                    return;
                }

                sugestoesAtuais.forEach((v, idx) => {
                    const numFmt = formatarNumeroVeiculo(v.prefixo);
                    const isSel = (idx === 0);
                    html += '<div class="item-sugestao-painel" data-idx="' + idx + '" style="display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9; background: ' + (isSel ? '#eff6ff' : '#ffffff') + '; transition: background 0.15s;">' +
                        '<div style="display: flex; align-items: center; gap: 9px;">' +
                            '<span style="font-size: 1.1rem;">🚌</span>' +
                            '<div>' +
                                '<div style="font-weight: 700; font-size: 0.92rem; color: #1e3a8a;">' + escapeHtml(numFmt) + '</div>' +
                                (v.placa ? '<div style="font-size: 0.74rem; color: #64748b;">Placa: ' + escapeHtml(v.placa) + '</div>' : '') +
                            '</div>' +
                        '</div>' +
                        '<div style="display: flex; align-items: center; gap: 6px;">' +
                            (v.jaRegistrado 
                                ? '<span style="font-size: 0.72rem; font-weight: 700; color: #15803d; background: #dcfce7; padding: 2px 7px; border-radius: 4px;">Já registrado (Ativar)</span>'
                                : '<span style="font-size: 0.72rem; font-weight: 700; color: #2563eb; background: #dbeafe; padding: 2px 7px; border-radius: 4px;">Registrar</span>') +
                        '</div>' +
                    '</div>';
                });

                if (!temExato) {
                    html += '<div class="btn-trigger-cadastrar-novo-veic" style="padding: 10px 14px; background: #f0fdf4; border-top: 1px solid #bbf7d0; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 8px;">' +
                        '<span style="font-size: 0.8rem; font-weight: 700; color: #166534;">Veículo "' + escapeHtml(digitos) + '" não cadastrado, deseja cadastrar novo veículo?</span>' +
                        '<span style="font-size: 0.75rem; font-weight: 800; color: #ffffff; background: #16a34a; padding: 4px 10px; border-radius: 6px; white-space: nowrap;">+ Cadastrar</span>' +
                    '</div>';
                }

                dropdown.innerHTML = html;
                dropdown.style.display = 'block';
                indiceSelecionado = 0;

                const btnCadFooter = dropdown.querySelector('.btn-trigger-cadastrar-novo-veic');
                if (btnCadFooter) {
                    btnCadFooter.addEventListener('mousedown', function(e) {
                        e.preventDefault();
                        fecharDropdown();
                        abrirModalNovoVeiculoContagem(termo);
                    });
                }

                dropdown.querySelectorAll('.item-sugestao-painel').forEach(el => {
                    el.addEventListener('mousedown', function(e) {
                        e.preventDefault();
                        const idx = parseInt(this.getAttribute('data-idx'));
                        if (!isNaN(idx) && sugestoesAtuais[idx]) {
                            adicionarOnibusDiretoContagem(sugestoesAtuais[idx]);
                            fecharDropdown();
                        }
                    });
                    el.addEventListener('mouseenter', function() {
                        const idx = parseInt(this.getAttribute('data-idx'));
                        atualizarDestaqueSugestao(idx);
                    });
                });
            }

            input.oninput = function() {
                renderizarDropdown(this.value);
            };

            input.onkeydown = function(e) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (sugestoesAtuais.length > 0) {
                        const prox = (indiceSelecionado + 1) % sugestoesAtuais.length;
                        atualizarDestaqueSugestao(prox);
                    }
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (sugestoesAtuais.length > 0) {
                        const ant = (indiceSelecionado - 1 + sugestoesAtuais.length) % sugestoesAtuais.length;
                        atualizarDestaqueSugestao(ant);
                    }
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    if (indiceSelecionado >= 0 && sugestoesAtuais[indiceSelecionado]) {
                        adicionarOnibusDiretoContagem(sugestoesAtuais[indiceSelecionado]);
                        fecharDropdown();
                    } else {
                        executarAdicionarOnibusPainel();
                    }
                } else if (e.key === 'Escape') {
                    fecharDropdown();
                }
            };

            input.onblur = function() {
                setTimeout(fecharDropdown, 250);
            };
        }

        function verificarBloqueioVeiculoNaoInformado() {
            if (isModoNaoInformadoSessao && document.querySelectorAll('#grid-onibus-registrados .btn-opcao-onibus').length >= 1) {
                const input = document.getElementById('input-busca-onibus-painel');
                if (input) input.value = '';
                alert('⚠️ Já existe um veículo registrado. Você deve apagar ou salvar uma contagem com o veículo já registrado antes de registrar outro.');
                return true;
            }
            return false;
        }

        // Executa a busca e adição do veículo digitado no input ao pressionar Enter
        function executarAdicionarOnibusPainel() {
            const input = document.getElementById('input-busca-onibus-painel');
            if (!input) return;
            const termo = (input.value || '').trim();
            const digitos = termo.replace(/\D/g, '');
            if (!digitos) {
                showToastNotification('⚠️ Digite apenas os números do prefixo do ônibus.');
                input.focus();
                return;
            }

            const maisProximos = buscarPrefixosMaisProximos(digitos, 1);
            if (!maisProximos || maisProximos.length === 0) {
                if (verificarBloqueioVeiculoNaoInformado()) {
                    return;
                }
                var tipoAtivo = (typeof window.activeTipoTransporte !== 'undefined' && window.activeTipoTransporte) ? window.activeTipoTransporte : getTipoTransporteAtual();
                var tipoMsg = '';
                if (tipoAtivo === 'stco') tipoMsg = ' (deve iniciar com 2 ou 3)';
                else if (tipoAtivo === 'brt') tipoMsg = ' (deve iniciar com 4)';
                showToastNotification('⚠️ Veículo não encontrado ou não permitido para ' + (tipoAtivo ? tipoAtivo.toUpperCase() : 'este transporte') + tipoMsg, 3000);
                input.focus();
                return;
            }

            adicionarOnibusDiretoContagem(maisProximos[0]);
        }

        function abrirModalNovoVeiculoContagem(prefixoInicial) {
            if (verificarBloqueioVeiculoNaoInformado()) {
                return;
            }
            const modal = document.getElementById('modalCadastrarNovoVeiculoContagem');
            const inpPref = document.getElementById('novoVeicPrefixo');
            const inpPlaca = document.getElementById('novoVeicPlaca');
            const selEmp = document.getElementById('novoVeicEmpresa');
            if (!modal) return;

            if (inpPref) inpPref.value = String(prefixoInicial || '').trim();
            if (inpPlaca) inpPlaca.value = '';
            if (selEmp) selEmp.value = '';

            modal.style.display = 'flex';
            modal.classList.add('active');
            document.documentElement.classList.add('modal-veiculos-open');
            document.body.classList.add('modal-veiculos-open');

            setTimeout(() => {
                if (inpPref && !inpPref.value) inpPref.focus();
                else if (inpPlaca) inpPlaca.focus();
            }, 80);
        }

        function fecharModalNovoVeiculoContagem() {
            const modal = document.getElementById('modalCadastrarNovoVeiculoContagem');
            if (!modal) return;
            modal.style.display = 'none';
            modal.classList.remove('active');
            document.documentElement.classList.remove('modal-veiculos-open');
            document.body.classList.remove('modal-veiculos-open');
        }

        function salvarNovoVeiculoContagem(event) {
            if (event) event.preventDefault();
            const inpPref = document.getElementById('novoVeicPrefixo');
            const inpPlaca = document.getElementById('novoVeicPlaca');
            const selEmp = document.getElementById('novoVeicEmpresa');
            const btn = document.getElementById('btnSalvarNovoVeiculoContagem');

            const prefixo = inpPref ? inpPref.value.trim() : '';
            const placa = inpPlaca ? inpPlaca.value.trim().toUpperCase() : '';
            const idEmpresa = selEmp ? selEmp.value : '';

            if (!prefixo) {
                alert('Informe o prefixo do veículo.');
                if (inpPref) inpPref.focus();
                return;
            }

            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Salvando...';
            }

            const formData = new FormData();
            formData.append('action', 'cadastrar_veiculo_contagem');
            formData.append('prefixo', prefixo);
            formData.append('placa', placa);
            formData.append('idEmpresa', idEmpresa);
            formData.append('ajax', '1');

            fetch('index.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Cadastrar e Usar Veículo';
                }
                if (data.success && data.veiculo) {
                    const v = data.veiculo;
                    window.frotaVeiculosDisponiveis = window.frotaVeiculosDisponiveis || [];
                    const existeFrota = window.frotaVeiculosDisponiveis.some(item => parseInt(item.idVeiculo) === parseInt(v.idVeiculo));
                    if (!existeFrota) {
                        window.frotaVeiculosDisponiveis.push({
                            idVeiculo: parseInt(v.idVeiculo),
                            prefixo: String(v.prefixo),
                            placa: String(v.placa || '')
                        });
                    }
                    const selEditV = document.getElementById('editIdVeiculo');
                    if (selEditV && !selEditV.querySelector('option[value="' + v.idVeiculo + '"]')) {
                        const opt = document.createElement('option');
                        opt.value = v.idVeiculo;
                        opt.textContent = formatarNumeroVeiculo(v.prefixo) + (v.placa ? ' (' + v.placa + ')' : '');
                        selEditV.appendChild(opt);
                    }
                    fecharModalNovoVeiculoContagem();
                    adicionarOnibusDiretoContagem(v);
                    showToastNotification('✓ ' + (data.message || 'Veículo cadastrado com sucesso!'), 2500);
                } else {
                    alert(data.message || 'Não foi possível cadastrar o veículo.');
                }
            })
            .catch(err => {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Cadastrar e Usar Veículo';
                }
                console.error('Erro ao cadastrar veículo:', err);
                alert('Erro de comunicação ao cadastrar o veículo.');
            });
        }

        // Adiciona um veículo diretamente aos registros da contagem atual
        function adicionarOnibusDiretoContagem(candidato) {
            if (!candidato || !candidato.idVeiculo) return;
            const novoId = parseInt(candidato.idVeiculo);

            var tipoAtivo = (typeof window.activeTipoTransporte !== 'undefined' && window.activeTipoTransporte) ? window.activeTipoTransporte : getTipoTransporteAtual();
            if (!veiculoCorrespondeTipoTransporte(candidato.prefixo, tipoAtivo)) {
                var tipoMsg = tipoAtivo === 'stco' ? 'prefixos com 2 ou 3' : (tipoAtivo === 'brt' ? 'prefixos com 4' : '');
                showToastNotification('⚠️ Veículo não permitido para ' + (tipoAtivo ? tipoAtivo.toUpperCase() : '') + ' (' + tipoMsg + ').', 3000);
                return;
            }

            const input = document.getElementById('input-busca-onibus-painel');
            if (input) {
                input.value = '';
            }

            const idsAtuais = [];
            let jaRegistrado = false;
            document.querySelectorAll('#grid-onibus-registrados .btn-opcao-onibus').forEach(btn => {
                const id = parseInt(btn.getAttribute('data-id-veiculo'));
                if (id) {
                    if (!idsAtuais.includes(id)) idsAtuais.push(id);
                    if (id === novoId) jaRegistrado = true;
                }
            });

            if (jaRegistrado) {
                selecionarOnibusContagem(novoId, candidato.prefixo);
                showToastNotification('✓ Ônibus ' + formatarNumeroVeiculo(candidato.prefixo) + ' selecionado para a contagem!', 2000);
                return;
            }

            if (isModoNaoInformadoSessao && idsAtuais.length >= 1) {
                alert('⚠️ Já existe um veículo registrado. Você deve apagar ou salvar uma contagem com o veículo já registrado antes de registrar outro.');
                return;
            }

            idsAtuais.push(novoId);

            if (typeof activeContagemId !== 'undefined' && activeContagemId > 0) {
                const formData = new FormData();
                formData.append('action', 'atualizar_veiculos_sessao');
                formData.append('idContagem', activeContagemId);
                formData.append('veiculosSelecionados', idsAtuais.join(','));
                formData.append('ajax', '1');

                fetch('index.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: formData
                })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        renderGridOnibusSessao(data.veiculos || []);
                        selecionarOnibusContagem(candidato.idVeiculo, candidato.prefixo);
                        showToastNotification('✓ Ônibus ' + formatarNumeroVeiculo(candidato.prefixo) + ' registrado com sucesso!', 2500);
                    } else {
                        alert(data.message || 'Erro ao registrar ônibus.');
                    }
                })
                .catch(err => {
                    console.error('Erro ao adicionar veículo:', err);
                    alert('Falha na comunicação ao registrar o ônibus.');
                });
            }
        }

        // Remove um veículo diretamente da grade de contagem
        function removerOnibusDiretoContagem(idVeiculo, event) {
            if (event) {
                event.stopPropagation();
                event.preventDefault();
            }
            idVeiculo = parseInt(idVeiculo);
            if (!idVeiculo) return;

            if (!confirm('Deseja remover este ônibus dos registros desta contagem?')) {
                return;
            }

            const idsAtuais = [];
            document.querySelectorAll('#grid-onibus-registrados .btn-opcao-onibus').forEach(btn => {
                const id = parseInt(btn.getAttribute('data-id-veiculo'));
                if (id && id !== idVeiculo && !idsAtuais.includes(id)) {
                    idsAtuais.push(id);
                }
            });

            if (typeof activeContagemId !== 'undefined' && activeContagemId > 0) {
                const formData = new FormData();
                formData.append('action', 'atualizar_veiculos_sessao');
                formData.append('idContagem', activeContagemId);
                formData.append('veiculosSelecionados', idsAtuais.join(','));
                formData.append('ajax', '1');

                fetch('index.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: formData
                })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        renderGridOnibusSessao(data.veiculos || []);
                        if (data.veiculos && data.veiculos.length === 1) {
                            selecionarOnibusContagem(data.veiculos[0].idVeiculo, data.veiculos[0].prefixo);
                        } else if (!data.veiculos || data.veiculos.length === 0) {
                            const editV = document.getElementById('editIdVeiculo');
                            if (editV) editV.value = '';
                            const destaqueBox = document.getElementById('destaque-selecao-ativa');
                            const badgeV = document.getElementById('badge-veiculo-ativo-mini');
                            if (destaqueBox) {
                                destaqueBox.style.background = '#fff7ed';
                                destaqueBox.style.borderColor = '#fed7aa';
                                const spanLabel = destaqueBox.querySelector('span');
                                if (spanLabel) spanLabel.style.color = '#c2410c';
                            }
                            if (badgeV) {
                                badgeV.textContent = 'Nenhum veículo selecionado';
                                badgeV.style.color = '#ea580c';
                            }
                        }
                        showToastNotification('Ônibus removido dos registros da contagem.');
                    }
                })
                .catch(err => console.error('Erro ao remover ônibus:', err));
            }
        }

        // Renderiza a grade de ônibus selecionados em tempo real na tela do contador
        function renderGridOnibusSessao(veiculos) {
            const grid = document.getElementById('grid-onibus-registrados');
            const badgeTotal = document.getElementById('badge-total-onibus-cadastrados');
            if (badgeTotal) {
                if (veiculos.length > 0) {
                    badgeTotal.textContent = veiculos.length + ' registrado(s)';
                    badgeTotal.style.color = '#2563eb';
                    badgeTotal.style.background = '#eff6ff';
                    badgeTotal.style.borderColor = '#bfdbfe';
                } else {
                    badgeTotal.textContent = 'Não informado';
                    badgeTotal.style.color = '#64748b';
                    badgeTotal.style.background = '#f1f5f9';
                    badgeTotal.style.borderColor = '#cbd5e1';
                }
            }
            if (!grid) return;

            if (veiculos.length === 0) {
                grid.innerHTML = '<div id="msg-sem-veiculos-painel" style="grid-column: 1 / -1; padding: 16px; text-align: center; color: #64748b; font-size: 0.85rem; background: #ffffff; border-radius: 8px; border: 1px dashed #cbd5e1;">Veículo: <strong>Não informado</strong> pelo gerente. Digite os números do prefixo acima caso queira informar um veículo.</div>';
                const editVeic = document.getElementById('editIdVeiculo');
                if (editVeic) editVeic.value = '';
                const destaqueBox = document.getElementById('destaque-selecao-ativa');
                const badgeV = document.getElementById('badge-veiculo-ativo-mini');
                if (destaqueBox) {
                    destaqueBox.style.background = '#fff7ed';
                    destaqueBox.style.borderColor = '#fed7aa';
                    const spanLabel = destaqueBox.querySelector('span');
                    if (spanLabel) spanLabel.style.color = '#c2410c';
                }
                if (badgeV) {
                    badgeV.textContent = 'Nenhum veículo selecionado';
                    badgeV.style.color = '#ea580c';
                }
                return;
            }

            const editVeic = document.getElementById('editIdVeiculo');
            const idAtivoAtual = editVeic ? parseInt(editVeic.value) : 0;
            const temMultiplos = (veiculos.length > 1);
            let temAtivo = false;

            let html = '';
            veiculos.forEach(v => {
                const isAtivo = (idAtivoAtual > 0 && parseInt(v.idVeiculo) === idAtivoAtual);
                if (isAtivo) temAtivo = true;
                const numFmt = escapeHtml(formatarNumeroVeiculo(v.prefixo));
                const pref = escapeHtml(v.prefixo);
                const plc = v.placa ? escapeHtml(v.placa) : '';
                const searchData = (v.prefixo + ' ' + numFmt + ' ' + (v.placa || '')).toLowerCase();

                html += '<button type="button" ' +
                    'class="btn-opcao-onibus ' + (isAtivo ? 'onibus-ativo' : '') + '" ' +
                    'id="btn-veiculo-opt-' + v.idVeiculo + '" ' +
                    'data-id-veiculo="' + v.idVeiculo + '" ' +
                    'data-prefixo="' + pref + '" ' +
                    'data-placa="' + plc + '" ' +
                    'data-search="' + searchData + '" ' +
                    'onclick="selecionarOnibusContagem(' + v.idVeiculo + ', \'' + pref.replace(/'/g, "\\'") + '\')" ' +
                    'style="display: flex; flex-direction: column; align-items: flex-start; padding: 10px 12px; border-radius: 10px; border: 2px solid ' + (isAtivo ? '#2563eb' : '#cbd5e1') + '; background: ' + (isAtivo ? '#eff6ff' : '#ffffff') + '; cursor: pointer; text-align: left; transition: all 0.2s; position: relative;">' +
                    '<div style="display: flex; align-items: center; justify-content: space-between; width: 100%; margin-bottom: 3px;">' +
                        '<span style="font-weight: 800; font-size: 0.95rem; color: ' + (isAtivo ? '#1d4ed8' : '#0f172a') + ';">' +
                            '🚌 ' + numFmt +
                        '</span>' +
                        '<div style="display: flex; align-items: center; gap: 4px;">' +
                            '<span class="badge-onibus-status" style="font-size: 0.68rem; font-weight: 800; color: #16a34a; background: #dcfce7; padding: 2px 6px; border-radius: 4px; display: ' + (isAtivo ? 'inline-block' : 'none') + ';">' +
                                '✓ ATIVO' +
                            '</span>' +
                            '<span onclick="removerOnibusDiretoContagem(' + v.idVeiculo + ', event)" title="Remover da contagem" style="font-size: 1.15rem; line-height: 1; color: #94a3b8; padding: 0 4px; border-radius: 4px; cursor: pointer; transition: color 0.15s;" onmouseover="this.style.color=\'#dc2626\'" onmouseout="this.style.color=\'#94a3b8\'">&times;</span>' +
                        '</div>' +
                    '</div>' +
                    (plc ? '<div style="font-size: 0.75rem; color: #64748b; font-weight: 600;">Placa: ' + plc + '</div>' : '') +
                '</button>';
            });

            grid.innerHTML = html;

            const destaqueBox = document.getElementById('destaque-selecao-ativa');
            const badgeV = document.getElementById('badge-veiculo-ativo-mini');

            if (veiculos.length === 1) {
                // Apenas quando tiver 1 veículo registrado ele fica ativo imediatamente
                if (!temAtivo) {
                    selecionarOnibusContagem(veiculos[0].idVeiculo, veiculos[0].prefixo);
                }
            } else if (temMultiplos && !temAtivo) {
                // Caso tenha mais de 1 veículo e nenhum ativo no momento, garante que nenhum fica ativo
                if (editVeic) editVeic.value = '';
                if (destaqueBox) {
                    destaqueBox.style.background = '#fff7ed';
                    destaqueBox.style.borderColor = '#fed7aa';
                    const spanLabel = destaqueBox.querySelector('span');
                    if (spanLabel) spanLabel.style.color = '#c2410c';
                }
                if (badgeV) {
                    badgeV.textContent = 'Nenhum ativo (clique em um ônibus abaixo)';
                    badgeV.style.color = '#ea580c';
                }
            }
        }

        function removerVeiculoSelecionado(id) {
            veiculosSelecionadosState = veiculosSelecionadosState.filter(function(v) {
                return String(v.id) !== String(id);
            });
            aplicarAlteracaoVeiculos();
        }

        function renderVeiculosChips() {
            var container = document.getElementById('container-veiculos-chips');
            var badgeTotal = document.getElementById('badge-contador-veiculos');
            var boxMain = document.getElementById('box-confirmar-veiculos-main');

            if (badgeTotal) {
                badgeTotal.textContent = veiculosSelecionadosState.length + ' selecionado(s)';
            }

            if (!container) return;

            if (veiculosSelecionadosState.length === 0) {
                container.innerHTML = '<span id="txt-sem-veiculo-hint" style="font-size: 0.82rem; color: #94a3b8; font-style: italic;">Nenhum veículo registrado ainda. Clique aqui para escolher os veículos da pesquisa.</span>';
                if (boxMain) boxMain.style.display = 'none';
                return;
            }

            var html = '';
            veiculosSelecionadosState.forEach(function(v) {
                var numFmt = formatarNumeroVeiculo(v.prefixo);
                html += '<span style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; background: #eff6ff; border: 1.5px solid #bfdbfe; border-radius: 9999px; font-size: 0.84rem; font-weight: 700; color: #1d4ed8; box-shadow: 0 1px 2px rgba(37,99,235,0.1);">';
                html += '🚌 ' + escapeHtml(numFmt);
                if (v.placa) html += ' <span style="font-weight: 500; font-size: 0.76rem; color: #64748b;">(' + escapeHtml(v.placa) + ')</span>';
                html += '<button type="button" onclick="removerVeiculoSelecionado(\'' + escapeHtml(v.id) + '\')" title="Remover" style="background: none; border: none; color: #94a3b8; cursor: pointer; padding: 0 0 0 4px; font-size: 1.1rem; line-height: 1; display: inline-flex; align-items: center;">&times;</button>';
                html += '</span>';
            });
            container.innerHTML = html;

            if (boxMain) {
                boxMain.style.display = 'flex';
            }
        }

        function atualizarInputsVeiculos() {
            var inputId = document.getElementById('select_idVeiculo');
            var inputMulti = document.getElementById('input_veiculosSelecionados');
            if (veiculosSelecionadosState.length === 1) {
                if (inputId) inputId.value = veiculosSelecionadosState[0].id;
                if (inputMulti) inputMulti.value = veiculosSelecionadosState[0].id;
            } else if (veiculosSelecionadosState.length > 1) {
                if (inputId) inputId.value = ''; // Quando tiver mais de 1 veículo registrado, nenhum começa ativo
                if (inputMulti) {
                    var ids = veiculosSelecionadosState.map(function(v) { return v.id; });
                    inputMulti.value = ids.join(',');
                }
            } else {
                if (inputId) inputId.value = '';
                if (inputMulti) inputMulti.value = '';
            }
        }

        // ==========================================
        // VALIDAÇÃO TOTAL PARA INICIAR CONTAGEM
        // ==========================================
        function checarStatusFormulario() {
            var formInit = document.getElementById('form-iniciar-contagem');
            if (!formInit) return { valido: true };

            var selPesquisa = document.getElementById('select_idPesquisa');
            var idPesquisa = selPesquisa ? selPesquisa.value : '';
            var faltaPesquisa = !idPesquisa || idPesquisa.trim() === '';

            var selLinha = document.getElementById('select_idLinha');
            var selLocal = document.getElementById('select_idLocal');
            var idLinha = selLinha ? selLinha.value : '';
            var idLocal = selLocal ? selLocal.value : '';

            var inputSentido = document.getElementById('input_sentido');
            var inputTipoOp = document.getElementById('input_tipoOperacao');
            var inputTipoCont = document.getElementById('input_tipoContagem');
            var inputCondTempo = document.getElementById('input_condicaoTempo');
            var inputTipoTransp = document.getElementById('input_tipoTransporte');

            var sentido = inputSentido ? inputSentido.value : '';
            var tipoOp = inputTipoOp ? inputTipoOp.value : '';
            var tipoCont = inputTipoCont ? inputTipoCont.value : '';
            var condTempo = inputCondTempo ? inputCondTempo.value : '';
            var tipoTransp = inputTipoTransp ? inputTipoTransp.value : '';

            var faltaLinha = !idLinha || idLinha.trim() === '';
            var faltaLocal = !idLocal || idLocal.trim() === '';
            var faltaVeiculo = false;
            var faltaViagem = false; // Viagem (Ida/Volta) é opcional na pesquisa
            var faltaOperacao = !tipoOp || tipoOp.trim() === '';
            var faltaContagem = !tipoCont || tipoCont.trim() === '';
            var faltaTempo = !condTempo || condTempo.trim() === '';
            var faltaTransporte = !tipoTransp || tipoTransp.trim() === '';

            var valido = !faltaPesquisa && !faltaLinha && !faltaLocal &&
                           !faltaOperacao && !faltaContagem &&
                           !faltaTempo && !faltaTransporte;

            return {
                valido: valido,
                faltaPesquisa: faltaPesquisa,
                faltaLinha: faltaLinha,
                faltaLocal: faltaLocal,
                faltaVeiculo: faltaVeiculo,
                faltaViagem: false,
                faltaOperacao: faltaOperacao,
                faltaContagem: faltaContagem,
                faltaTempo: faltaTempo,
                faltaTransporte: faltaTransporte,
                isNaoInformado: true
            };
        }

        var popupTimerPendencias = null;

        // Exibe popup no topo da tela com aviso de seleções obrigatórias pendentes
        function exibirPopupSelecoesPendentes(status) {
            var popup = document.getElementById('popup-selecoes-pendentes-topo');
            if (!popup) return;

            var primeiroElemento = null;

            if (status.faltaPesquisa && !primeiroElemento) primeiroElemento = document.getElementById('select_idPesquisa');
            if (status.faltaLinha && !primeiroElemento) primeiroElemento = document.getElementById('select_idLinha');
            if (status.faltaLocal && !primeiroElemento) primeiroElemento = document.getElementById('select_idLocal');
            if (status.faltaVeiculo && !primeiroElemento) primeiroElemento = document.getElementById('veiculo-section-group');
            if (status.faltaViagem && !primeiroElemento) primeiroElemento = document.getElementById('input_sentido');
            if (status.faltaOperacao && !primeiroElemento) primeiroElemento = document.getElementById('input_tipoOperacao');
            if (status.faltaContagem && !primeiroElemento) primeiroElemento = document.getElementById('input_tipoContagem');
            if (status.faltaTempo && !primeiroElemento) primeiroElemento = document.getElementById('input_condicaoTempo');
            if (status.faltaTransporte && !primeiroElemento) primeiroElemento = document.getElementById('input_tipoTransporte');

            // Exibe o popup no topo da tela com transição suave
            popup.style.display = 'block';
            popup.style.opacity = '0';
            popup.style.transform = 'translate(-50%, -20px)';
            setTimeout(function() {
                popup.style.transition = 'all 0.3s cubic-bezier(0.16, 1, 0.3, 1)';
                popup.style.opacity = '1';
                popup.style.transform = 'translate(-50%, 0)';
            }, 10);

            // Rola suavemente até o primeiro campo pendente e destaca visualmente
            if (primeiroElemento) {
                var elFoco = primeiroElemento.closest('.cb-searchable-container') || primeiroElemento.closest('.panel-card') || primeiroElemento;
                elFoco.scrollIntoView({ behavior: 'smooth', block: 'center' });
                elFoco.style.transition = 'all 0.3s ease';
                elFoco.style.boxShadow = '0 0 0 3px rgba(234, 88, 12, 0.4)';
                setTimeout(function() {
                    elFoco.style.boxShadow = '';
                }, 2500);
            }

            // Fecha automaticamente após 8 segundos
            if (popupTimerPendencias) clearTimeout(popupTimerPendencias);
            popupTimerPendencias = setTimeout(function() {
                fecharPopupSelecoesPendentes();
            }, 8000);
        }

        // Fecha o popup de pendências no topo
        function fecharPopupSelecoesPendentes() {
            var popup = document.getElementById('popup-selecoes-pendentes-topo');
            if (!popup || popup.style.display === 'none') return;
            popup.style.transition = 'all 0.25s ease';
            popup.style.opacity = '0';
            popup.style.transform = 'translate(-50%, -20px)';
            setTimeout(function() {
                popup.style.display = 'none';
            }, 250);
            if (popupTimerPendencias) clearTimeout(popupTimerPendencias);
        }

        // Intercepta a tentativa de entrar no painel de contagem sem as seleções
        function tentarEntrarPainelContagem(e) {
            var status = checarStatusFormulario();
            if (!status.valido) {
                if (e) {
                    e.preventDefault();
                    e.stopPropagation();
                }
                exibirPopupSelecoesPendentes(status);
                return false;
            }
            fecharPopupSelecoesPendentes();
            return true;
        }

        function atualizarBotaoIniciar() {
            var btn = document.getElementById('btn-iniciar-contagem');
            if (!btn) return;

            var status = checarStatusFormulario();

            // O botão permanece clicável para disparar o popup no topo caso o usuário tente entrar sem preencher tudo
            btn.disabled = false;
            btn.removeAttribute('disabled');
            if (!status.valido) {
                btn.classList.add('is-pendente');
                btn.style.opacity = '0.55';
                btn.style.cursor = 'not-allowed';
            } else {
                btn.classList.remove('is-pendente');
                btn.style.opacity = '1';
                btn.style.cursor = 'pointer';
                fecharPopupSelecoesPendentes();
            }
        }

        // Fechar modal ao clicar fora / ESC e bloquear scroll da tela de fundo enquanto modal estiver aberto
        document.addEventListener('DOMContentLoaded', function() {
            var modalV = document.getElementById('modalSelecaoVeiculos');
            if (modalV) {
                modalV.addEventListener('click', function(e) {
                    if (e.target === modalV || e.target.parentElement === modalV) {
                        closeModalVeiculos();
                    }
                });
                modalV.addEventListener('wheel', function(e) {
                    var scrollableBox = e.target.closest('#lista-veiculos-modal, #lista-veiculos-selecionados-lateral');
                    if (!scrollableBox) {
                        e.preventDefault();
                        return;
                    }
                    var atTop = scrollableBox.scrollTop <= 0 && e.deltaY < 0;
                    var atBottom = scrollableBox.scrollTop + scrollableBox.clientHeight >= scrollableBox.scrollHeight - 1 && e.deltaY > 0;
                    if (atTop || atBottom) {
                        e.preventDefault();
                    }
                }, { passive: false });
            }
            var modalNovoVeic = document.getElementById('modalCadastrarNovoVeiculoContagem');
            if (modalNovoVeic) {
                modalNovoVeic.addEventListener('click', function(e) {
                    if (e.target === modalNovoVeic) {
                        fecharModalNovoVeiculoContagem();
                    }
                });
            }
            var inpNovoPlaca = document.getElementById('novoVeicPlaca');
            if (inpNovoPlaca) {
                inpNovoPlaca.addEventListener('input', function() {
                    var raw = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
                    var formatted = '';
                    for (var i = 0; i < raw.length && i < 7; i++) {
                        var ch = raw[i];
                        if (i < 3) {
                            if (/[A-Z]/.test(ch)) formatted += ch;
                        } else if (i === 3) {
                            if (/[0-9]/.test(ch)) formatted += '-' + ch;
                        } else if (i === 4) {
                            if (/[A-Z0-9]/.test(ch)) formatted += ch;
                        } else {
                            if (/[0-9]/.test(ch)) formatted += ch;
                        }
                    }
                    this.value = formatted;
                });
            }
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    if (modalV && modalV.classList.contains('active')) {
                        closeModalVeiculos();
                    }
                    if (modalNovoVeic && modalNovoVeic.classList.contains('active')) {
                        fecharModalNovoVeiculoContagem();
                    }
                }
            });
            if (typeof inicializarBrowserOnibusPainel === 'function') {
                inicializarBrowserOnibusPainel();
            }
        });


        // --- MOTOR DE PAGINAÇÃO DAS TABELAS DO DASHBOARD ---
        const dashPaginationState = {
            'tbl-t1': { currentPage: 1, pageSize: 10, query: '' }
        };

        function filterTableRows(tableId, query) {
            if (dashPaginationState[tableId]) {
                dashPaginationState[tableId].query = (query || '').toLowerCase().trim();
                dashPaginationState[tableId].currentPage = 1;
                renderDashTablePagination(tableId);
            } else {
                const table = document.getElementById(tableId);
                if (!table) return;
                const q = (query || '').toLowerCase().trim();
                const rows = table.querySelectorAll('tbody tr');
                rows.forEach(row => {
                    if (row.cells.length <= 1) return;
                    const text = row.textContent.toLowerCase();
                    row.style.display = text.includes(q) ? '' : 'none';
                });
            }
        }

        function changeDashTablePage(tableId, page) {
            if (dashPaginationState[tableId]) {
                dashPaginationState[tableId].currentPage = page;
                renderDashTablePagination(tableId);
                const tableContainer = document.getElementById('container-' + tableId.replace('tbl-', 'dash-'));
                if (tableContainer) {
                    tableContainer.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            }
        }

        function changeDashTablePageSize(tableId, newSize) {
            if (dashPaginationState[tableId]) {
                dashPaginationState[tableId].pageSize = (newSize === 'all') ? 'all' : parseInt(newSize, 10);
                dashPaginationState[tableId].currentPage = 1;
                renderDashTablePagination(tableId);
            }
        }

        function updateDashTableFooterTotals(tableId, rows) {
            const table = document.getElementById(tableId);
            if (!table) return;
            const tfoot = table.querySelector('tfoot');
            if (!tfoot) return;

            let totalEmb = 0;
            let totalDes = 0;
            let totalPax = 0;
            let totalBus = 0;
            let totalViag = 0;
            let somaOcupPctBus = 0;

            rows.forEach(r => {
                const bus = parseInt(r.getAttribute('data-onibus') || '1', 10) || 1;
                const ocupVal = parseFloat(r.getAttribute('data-ocup-val') || '0') || 0;
                totalEmb += parseInt(r.getAttribute('data-emb') || '0', 10) || 0;
                totalDes += parseInt(r.getAttribute('data-des') || '0', 10) || 0;
                totalPax += parseInt(r.getAttribute('data-pax') || '0', 10) || 0;
                totalBus += bus;
                totalViag += parseInt(r.getAttribute('data-viag') || '0', 10) || 0;
                somaOcupPctBus += (ocupVal * bus);
            });

            const labelCell = tfoot.querySelector('.foot-label-onibus');
            if (labelCell) {
                const suffix = labelCell.getAttribute('data-suffix') || 'ônibus';
                labelCell.innerHTML = `<span>📊 TOTAL GERAL (${totalBus.toLocaleString('pt-BR')} ${suffix}):</span>`;
            }

            const viagCell = tfoot.querySelector('.foot-val-viag');
            if (viagCell) viagCell.textContent = totalViag.toLocaleString('pt-BR');

            const embCell = tfoot.querySelector('.foot-val-emb');
            if (embCell) embCell.textContent = totalEmb.toLocaleString('pt-BR');

            const desCell = tfoot.querySelector('.foot-val-des');
            if (desCell) desCell.textContent = totalDes.toLocaleString('pt-BR');

            const paxCell = tfoot.querySelector('.foot-val-pax');
            if (paxCell) paxCell.textContent = totalPax.toLocaleString('pt-BR');

            const ocupFootCell = tfoot.querySelector('.col-metric-ocup-foot');
            if (ocupFootCell) {
                const mediaVal = totalBus > 0 ? (somaOcupPctBus / totalBus) : 0;
                const mediaFmt = mediaVal.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
                ocupFootCell.textContent = `Média: ${mediaFmt}%`;
            }
        }

        function renderDashTablePagination(tableId) {
            const table = document.getElementById(tableId);
            if (!table) return;

            const state = dashPaginationState[tableId] || { currentPage: 1, pageSize: 10, query: '' };
            const q = state.query;
            const pageSize = state.pageSize;

            const allRows = Array.from(table.querySelectorAll('tbody tr')).filter(r => {
                return !(r.cells.length === 1 && r.cells[0].colSpan > 1) && !r.classList.contains('dash-empty-filter-row');
            });

            // 1. Filtrar linhas pelo campo de busca
            const matchingRows = [];
            allRows.forEach(row => {
                const text = row.textContent.toLowerCase();
                const matches = (q === '' || text.indexOf(q) !== -1);
                if (matches) {
                    row.removeAttribute('data-search-hidden');
                    matchingRows.push(row);
                } else {
                    row.setAttribute('data-search-hidden', 'true');
                    row.style.display = 'none';
                }
            });

            // Atualizar TOTAL GERAL e Média de Passageiros por Ônibus no rodapé (na coluna de Ocupação)
            updateDashTableFooterTotals(tableId, matchingRows);

            const totalMatching = matchingRows.length;
            const containerPg = document.getElementById(tableId + '-pagination');

            // Linha de resultado vazio na busca
            let emptyMsgRow = table.querySelector('.dash-empty-filter-row');
            if (totalMatching === 0) {
                if (!emptyMsgRow) {
                    const colCount = table.querySelectorAll('thead th').length || 8;
                    emptyMsgRow = document.createElement('tr');
                    emptyMsgRow.className = 'dash-empty-filter-row';
                    emptyMsgRow.innerHTML = `<td colspan="${colCount}" style="text-align: center; padding: 25px; color: #94a3b8; font-weight: 600;">Nenhum registro encontrado para os termos da busca.</td>`;
                    table.querySelector('tbody').appendChild(emptyMsgRow);
                }
                emptyMsgRow.style.display = '';
                if (containerPg) {
                    containerPg.innerHTML = `<span style="font-size: 0.83rem; color: #94a3b8; font-weight: 600;">Nenhum registro localizado</span>`;
                }
                return;
            } else if (emptyMsgRow) {
                emptyMsgRow.style.display = 'none';
            }

            // 2. Calcular paginação
            const effectivePageSize = (pageSize === 'all') ? totalMatching : pageSize;
            const totalPages = Math.max(1, Math.ceil(totalMatching / effectivePageSize));

            if (state.currentPage > totalPages) state.currentPage = totalPages;
            if (state.currentPage < 1) state.currentPage = 1;

            const startIndex = (state.currentPage - 1) * effectivePageSize;
            const endIndex = Math.min(startIndex + effectivePageSize, totalMatching);

            // 3. Exibir somente a fatia da página atual
            matchingRows.forEach((row, idx) => {
                if (idx >= startIndex && idx < endIndex) {
                    row.style.display = '';
                    row.removeAttribute('data-page-hidden');
                } else {
                    row.style.display = 'none';
                    row.setAttribute('data-page-hidden', 'true');
                }
            });

            if (!containerPg) return;

            // 4. Texto informativo
            const infoText = (pageSize === 'all' || totalMatching <= 10) 
                ? `Total de <strong>${totalMatching}</strong> registro${totalMatching === 1 ? '' : 's'}`
                : `Mostrando <strong>${startIndex + 1}</strong> a <strong>${endIndex}</strong> de <strong>${totalMatching}</strong> registros &nbsp;(Página <strong>${state.currentPage}</strong> de <strong>${totalPages}</strong>)`;

            // 5. Seletor de tamanho da página
            const sizeSelectorHtml = `
                <div style="display: inline-flex; align-items: center; gap: 8px; font-size: 0.82rem; color: #64748b;">
                    <span>Exibir:</span>
                    <select onchange="changeDashTablePageSize('${tableId}', this.value)" style="border: 1px solid #cbd5e1; border-radius: 8px; padding: 5px 9px; font-size: 0.82rem; font-weight: 700; color: #334155; background: #f8fafc; cursor: pointer; outline: none;">
                        <option value="10" ${pageSize === 10 ? 'selected' : ''}>10 / pág</option>
                        <option value="25" ${pageSize === 25 ? 'selected' : ''}>25 / pág</option>
                        <option value="50" ${pageSize === 50 ? 'selected' : ''}>50 / pág</option>
                        <option value="all" ${pageSize === 'all' ? 'selected' : ''}>Todos (${totalMatching})</option>
                    </select>
                </div>
            `;

            // 6. Botões de navegação das páginas
            let buttonsHtml = '';
            if (totalPages > 1 && pageSize !== 'all') {
                buttonsHtml += `<div style="display: inline-flex; gap: 5px; align-items: center; flex-wrap: wrap;">`;

                // Botão Anterior
                const prevDisabled = (state.currentPage <= 1);
                buttonsHtml += `<button type="button" class="dash-pg-btn" ${prevDisabled ? 'disabled' : ''} onclick="changeDashTablePage('${tableId}', ${state.currentPage - 1})" style="border: 1px solid #cbd5e1; background: ${prevDisabled ? '#f1f5f9' : '#ffffff'}; color: ${prevDisabled ? '#94a3b8' : '#334155'}; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: ${prevDisabled ? 'not-allowed' : 'pointer'}; transition: all 0.2s;">&lsaquo; Anterior</button>`;

                // Numeração das Páginas
                const maxButtons = 5;
                let startBtn = Math.max(1, state.currentPage - 2);
                let endBtn = Math.min(totalPages, startBtn + maxButtons - 1);
                if (endBtn - startBtn < maxButtons - 1) {
                    startBtn = Math.max(1, endBtn - maxButtons + 1);
                }

                if (startBtn > 1) {
                    buttonsHtml += `<button type="button" class="dash-pg-btn" onclick="changeDashTablePage('${tableId}', 1)" style="border: 1px solid #cbd5e1; background: #ffffff; color: #334155; padding: 6px 10px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer;">1</button>`;
                    if (startBtn > 2) {
                        buttonsHtml += `<span style="color: #94a3b8; padding: 0 4px; font-weight: 700;">...</span>`;
                    }
                }

                for (let p = startBtn; p <= endBtn; p++) {
                    const isActive = (p === state.currentPage);
                    buttonsHtml += `<button type="button" class="dash-pg-btn" onclick="changeDashTablePage('${tableId}', ${p})" style="border: 1px solid ${isActive ? '#2563eb' : '#cbd5e1'}; background: ${isActive ? '#2563eb' : '#ffffff'}; color: ${isActive ? '#ffffff' : '#334155'}; padding: 6px 11px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; ${isActive ? 'box-shadow: 0 2px 6px rgba(37,99,235,0.25);' : ''}">${p}</button>`;
                }

                if (endBtn < totalPages) {
                    if (endBtn < totalPages - 1) {
                        buttonsHtml += `<span style="color: #94a3b8; padding: 0 4px; font-weight: 700;">...</span>`;
                    }
                    buttonsHtml += `<button type="button" class="dash-pg-btn" onclick="changeDashTablePage('${tableId}', ${totalPages})" style="border: 1px solid #cbd5e1; background: #ffffff; color: #334155; padding: 6px 10px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer;">${totalPages}</button>`;
                }

                // Botão Próximo
                const nextDisabled = (state.currentPage >= totalPages);
                buttonsHtml += `<button type="button" class="dash-pg-btn" ${nextDisabled ? 'disabled' : ''} onclick="changeDashTablePage('${tableId}', ${state.currentPage + 1})" style="border: 1px solid #cbd5e1; background: ${nextDisabled ? '#f1f5f9' : '#ffffff'}; color: ${nextDisabled ? '#94a3b8' : '#334155'}; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: ${nextDisabled ? 'not-allowed' : 'pointer'}; transition: all 0.2s;">Próximo &rsaquo;</button>`;

                buttonsHtml += `</div>`;
            }

            containerPg.innerHTML = `
                <div style="font-size: 0.84rem; color: #64748b;">
                    ${infoText}
                </div>
                <div style="display: flex; align-items: center; gap: 14px; flex-wrap: wrap;">
                    ${sizeSelectorHtml}
                    ${buttonsHtml}
                </div>
            `;
        }

        function initDashTablesPagination() {
            ['tbl-t1'].forEach(tableId => {
                if (document.getElementById(tableId)) {
                    renderDashTablePagination(tableId);
                }
            });
        }

        const dashKpisByTable = <?php echo json_encode($dashKpisMap, JSON_UNESCAPED_UNICODE); ?>;

        function updateDashKpiCards(targetId) {
            if (!dashKpisByTable) return;
            const data = dashKpisByTable[targetId] || dashKpisByTable['dash-t1'];
            if (!data) return;

            const fields = [
                { id: 'kpi-total-viagens', val: data.viagens },
                { id: 'kpi-total-passageiros', val: data.passageiros },
                { id: 'kpi-media-pax-onibus', val: data.mediaPax || '0,0%' }
            ];

            fields.forEach(f => {
                const el = document.getElementById(f.id);
                if (el) {
                    el.style.opacity = '0.2';
                    el.style.transform = 'translateY(-3px)';
                    setTimeout(() => {
                        el.innerText = f.val;
                        el.style.opacity = '1';
                        el.style.transform = 'translateY(0)';
                    }, 120);
                }
            });

            const mediaSub = document.getElementById('kpi-media-pax-sub');
            if (mediaSub) {
                const qtdBus = data.qtdOnibus || 0;
                mediaSub.innerText = 'Média em ' + qtdBus.toLocaleString('pt-BR') + ' ônibus';
            }

            const subLabels = document.querySelectorAll('.kpi-sub-label');
            subLabels.forEach(el => {
                el.innerText = data.contextLabel || 'Total selecionado';
            });
        }

        function switchDashTable(targetId, btnElement) {
            const buttons = document.querySelectorAll('.dash-nav-btn');
            buttons.forEach(b => {
                b.style.background = '#f1f5f9';
                b.style.color = '#475569';
                b.style.border = '1px solid #cbd5e1';
                b.style.boxShadow = 'none';
                b.classList.remove('active');
            });

            if (btnElement) {
                btnElement.style.background = '#2563eb';
                btnElement.style.color = '#ffffff';
                btnElement.style.border = 'none';
                btnElement.style.boxShadow = '0 2px 6px rgba(37,99,235,0.25)';
                btnElement.classList.add('active');
            }

            // Atualiza os cartões de KPI (Total de Viagens, Embarques, Desembarques, Ocupação e Passageiros) para a tabela selecionada
            updateDashKpiCards(targetId);

            const containers = document.querySelectorAll('.dash-table-card');
            if (targetId === 'dash-all') {
                containers.forEach(c => c.style.display = 'block');
            } else {
                containers.forEach(c => {
                    if (c.id === 'container-' + targetId) {
                        c.style.display = 'block';
                    } else {
                        c.style.display = 'none';
                    }
                });
            }

            // Atualiza a paginação da tabela selecionada
            const selectedTableId = targetId.replace('dash-', 'tbl-');
            window.currentDashActiveTable = (targetId === 'dash-all') ? 'tbl-t1' : selectedTableId;
            if (dashPaginationState[selectedTableId]) {
                renderDashTablePagination(selectedTableId);
            }
        }

        function triggerInputPicker(container, evt) {
            const e = evt || window.event;
            if (!container) return;
            const input = container.querySelector('input, select');
            if (!input) return;
            
            // Se o clique veio diretamente de um <select>, o próprio navegador já abre nativamente o menu de opções
            if (e && e.target && e.target.tagName === 'SELECT') {
                return;
            }

            try {
                input.focus();
            } catch (err) {}

            // Para inputs de data, hora ou quando o usuário clica na caixa/label do select:
            if (typeof input.showPicker === 'function') {
                try {
                    input.showPicker();
                    return;
                } catch (err) {}
            }

            try {
                input.click();
            } catch (err) {}
        }

        document.addEventListener('DOMContentLoaded', function() {
            var filterPickers = document.querySelectorAll('.filter-box-clickable input[type="date"], .filter-box-clickable input[type="time"]');
            filterPickers.forEach(function(el) {
                el.addEventListener('click', function(e) {
                    if (typeof this.showPicker === 'function') {
                        try {
                            this.showPicker();
                        } catch (err) {}
                    }
                });
            });
        });

        function toggleExportMenu(menuId, event) {
            if (event) event.stopPropagation();
            const allMenus = document.querySelectorAll('.export-menu-box');
            allMenus.forEach(m => {
                if (m.id !== menuId) m.style.display = 'none';
            });
            const targetMenu = document.getElementById(menuId);
            if (targetMenu) {
                targetMenu.style.display = (targetMenu.style.display === 'block') ? 'none' : 'block';
            }
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('.export-dropdown-wrapper')) {
                const allMenus = document.querySelectorAll('.export-menu-box');
                allMenus.forEach(m => m.style.display = 'none');
            }
        });

        function exportTable(tableId, format, filename) {
            const allMenus = document.querySelectorAll('.export-menu-box');
            allMenus.forEach(m => m.style.display = 'none');

            const exportName = filename || 'Relatorio_Contagens_contaBuzu';

            if (format === 'csv') {
                exportToCSV('all', exportName);
            } else if (format === 'doc') {
                exportToDOC('all', exportName);
            } else if (format === 'pdf') {
                exportAllDashTablesToPDF(exportName);
            }
        }
        window.exportTable = exportTable;

        function sanitizeTextForPDF(str) {
            if (str === null || str === undefined) return '';
            let s = String(str);
            if (typeof s.normalize === 'function') {
                s = s.normalize('NFC');
            }
            s = s
                .replace(/[\u2014\u2013\u2212]/g, '-')
                .replace(/[\u2018\u2019\u201A\u201B]/g, "'")
                .replace(/[\u201C\u201D\u201E\u201F]/g, '"')
                .replace(/\u2026/g, '...')
                .replace(/\u2022/g, '-')
                .replace(/\u00A0/g, ' ')
                .replace(/[\u200B-\u200D\uFEFF\uFE0E\uFE0F]/g, '');

            let clean = '';
            for (let i = 0; i < s.length; i++) {
                const code = s.charCodeAt(i);
                if (code === 10 || (code >= 32 && code <= 255)) {
                    clean += s[i];
                }
            }
            return clean
                .split('\n')
                .map(line => line.replace(/\s+/g, ' ').trim())
                .filter(Boolean)
                .join('\n');
        }

        function extractCleanCellText(cell, forPdf) {
            if (!cell) return '';
            const clone = cell.cloneNode(true);
            clone.querySelectorAll('.cb-avatar-initial').forEach(el => el.remove());
            clone.querySelectorAll('span').forEach(sp => {
                if (sp.style && sp.style.display === 'block') {
                    sp.insertAdjacentText('beforebegin', forPdf ? '\n' : ' - ');
                }
            });
            const raw = clone.textContent || '';
            if (forPdf) {
                return sanitizeTextForPDF(raw);
            }
            return sanitizeTextForPDF(raw).replace(/\n+/g, ' ');
        }

        function parseCssColorToRgb(cssStr, fallbackRgb) {
            if (!cssStr) return fallbackRgb || null;
            const s = String(cssStr).trim();
            if (!s || s === 'transparent' || s === 'inherit' || s === 'initial') return fallbackRgb || null;
            const hexMatch = s.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
            if (hexMatch) {
                let hex = hexMatch[1];
                if (hex.length === 3) {
                    hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
                }
                return [
                    parseInt(hex.substring(0, 2), 16),
                    parseInt(hex.substring(2, 4), 16),
                    parseInt(hex.substring(4, 6), 16)
                ];
            }
            const rgbMatch = s.match(/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)(?:\s*,\s*([0-9.]+))?\s*\)/i);
            if (rgbMatch) {
                const a = rgbMatch[4] !== undefined ? parseFloat(rgbMatch[4]) : 1;
                if (a === 0) return fallbackRgb || null;
                if (a < 1) {
                    return [
                        Math.round(parseInt(rgbMatch[1], 10) * a + 255 * (1 - a)),
                        Math.round(parseInt(rgbMatch[2], 10) * a + 255 * (1 - a)),
                        Math.round(parseInt(rgbMatch[3], 10) * a + 255 * (1 - a))
                    ];
                }
                return [
                    parseInt(rgbMatch[1], 10),
                    parseInt(rgbMatch[2], 10),
                    parseInt(rgbMatch[3], 10)
                ];
            }
            return fallbackRgb || null;
        }

        function getDashboardTableTitles(tableId, fallbackFilename) {
            const cardId = 'container-' + String(tableId).replace(/^tbl-/, 'dash-');
            const card = document.getElementById(cardId);
            let mainTitle = (fallbackFilename || 'Relatorio Contagens contaBuzu').replace(/_/g, ' ');
            let subDesc = '';
            if (card) {
                const h3 = card.querySelector('.panel-card-header h3');
                const p = card.querySelector('.panel-card-header p');
                if (h3) {
                    const cleanH3 = sanitizeTextForPDF(h3.textContent);
                    if (cleanH3) mainTitle = cleanH3;
                }
                if (p) {
                    const cleanP = sanitizeTextForPDF(p.textContent);
                    if (cleanP) subDesc = cleanP;
                }
            }
            return { mainTitle, subDesc };
        }

        function getDashTablesListForExport(tableId) {
            if (!tableId || tableId === 'all' || /^tbl-t[1-5]$/.test(String(tableId))) {
                return ['tbl-t1'].filter(id => !!document.getElementById(id));
            }
            return document.getElementById(tableId) ? [tableId] : [];
        }

        function syncTableFooterWithAllFilteredRows(tableId) {
            const table = document.getElementById(tableId);
            if (!table) return [];
            const tbody = table.querySelector('tbody');
            if (!tbody) return [];
            const allFilterRows = Array.from(tbody.querySelectorAll('tr')).filter(r => {
                if (r.classList.contains('dash-empty-filter-row')) return false;
                if (r.children.length === 1 && r.children[0].colSpan > 1) return false;
                return true;
            });
            try {
                if (typeof updateDashTableFooterTotals === 'function') {
                    updateDashTableFooterTotals(tableId, allFilterRows);
                }
            } catch (e) {}
            return allFilterRows;
        }

        function exportToCSV(tableId, filename) {
            const table = document.getElementById('tbl-t1');
            if (!table) return;

            const allFilterRows = syncTableFooterWithAllFilteredRows('tbl-t1');
            const ocupHeaderEl = table.querySelector('thead .col-metric-ocup-header');
            const ocupHeaderLabel = ocupHeaderEl ? extractCleanCellText(ocupHeaderEl, false) : 'Ocupação (%)';

            const headers = [
                'ID',
                'Pesquisa',
                'Data',
                'Hora',
                'Empresa',
                'Local',
                'Linha',
                'Veículo',
                'Viagem',
                'Embarque/Desembarque',
                'Passageiros',
                ocupHeaderLabel || 'Ocupação (%)',
                'Pesquisador',
                'Função / Cargo'
            ];

            const toCsvLine = (arr) => arr.map(val => {
                const s = sanitizeTextForPDF(val == null ? '' : String(val)).replace(/\n+/g, ' ').replace(/"/g, '""');
                return '"' + s + '"';
            }).join(';');

            let csv = [];
            csv.push(toCsvLine(headers));

            allFilterRows.forEach(row => {
                const cols = row.querySelectorAll('td');
                if (cols.length < 12) return;

                const idVal     = extractCleanCellText(cols[0], false);
                const pesqNome  = extractCleanCellText(cols[1], false);
                const dataVal   = extractCleanCellText(cols[2], false);
                const horaVal   = extractCleanCellText(cols[3], false);
                const empVal    = extractCleanCellText(cols[4], false);
                const locVal    = extractCleanCellText(cols[5], false);
                const linVal    = extractCleanCellText(cols[6], false);
                const veicVal   = extractCleanCellText(cols[7], false);
                const viagVal   = extractCleanCellText(cols[8], false);
                const embDesVal = extractCleanCellText(cols[9], false);
                const paxVal    = extractCleanCellText(cols[10], false);
                const ocupVal   = extractCleanCellText(cols[11], false);
                const pesqVal   = cols[12] ? extractCleanCellText(cols[12], false) : (row.getAttribute('data-pesquisador') || '');
                const cargoVal  = row.getAttribute('data-cargo') || 'Pesquisador';

                csv.push(toCsvLine([
                    idVal,
                    pesqNome,
                    dataVal,
                    horaVal,
                    empVal,
                    locVal,
                    linVal,
                    veicVal,
                    viagVal,
                    embDesVal,
                    paxVal,
                    ocupVal,
                    pesqVal,
                    cargoVal
                ]));
            });

            const tfoot = table.querySelector('tfoot');
            if (tfoot && allFilterRows.length > 0) {
                const lblEl  = tfoot.querySelector('.foot-label-onibus');
                const paxEl  = tfoot.querySelector('.foot-val-pax');
                const ocupEl = tfoot.querySelector('.col-metric-ocup-foot');

                csv.push(toCsvLine([
                    lblEl ? extractCleanCellText(lblEl, false).replace(/:$/, '') : 'TOTAL GERAL',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '-',
                    paxEl ? extractCleanCellText(paxEl, false) : '0',
                    ocupEl ? extractCleanCellText(ocupEl, false) : '',
                    '',
                    ''
                ]));
            }

            const csvContent = '\uFEFF' + csv.join('\n');
            const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.setAttribute('download', (filename || 'Relatorio_Contagens_contaBuzu') + '.csv');
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        function getExportKpiMetrics(tableId) {
            if (tableId && typeof dashKpisByTable === 'object' && dashKpisByTable) {
                const dashKey = String(tableId).replace(/^tbl-/, 'dash-');
                const mapData = dashKpisByTable[dashKey];
                if (mapData) {
                    return {
                        viag: sanitizeTextForPDF(mapData.viagens),
                        pax: sanitizeTextForPDF(mapData.passageiros),
                        mediaPax: mapData.mediaPax ? sanitizeTextForPDF(mapData.mediaPax) : null
                    };
                }
            }
            const kpiViag = document.getElementById('kpi-total-viagens');
            const kpiPax = document.getElementById('kpi-total-passageiros');
            if (!kpiPax) return null;
            return {
                viag: kpiViag ? sanitizeTextForPDF(kpiViag.innerText) : null,
                pax: sanitizeTextForPDF(kpiPax.innerText),
                mediaPax: null
            };
        }

        function exportToDOC(tableId, filename) {
            const tableIds = getDashTablesListForExport(tableId);
            if (tableIds.length === 0) return;

            const generatedAt = new Date().toLocaleString('pt-BR');
            let sectionsHtml = '';

            tableIds.forEach((tId, idx) => {
                const table = document.getElementById(tId);
                if (!table) return;

                const allFilterRows = syncTableFooterWithAllFilteredRows(tId);
                const clone = table.cloneNode(true);
                clone.querySelectorAll('tr.dash-empty-filter-row').forEach(r => r.remove());

                // Garante que 100% das linhas do filtro fiquem visíveis no documento exportado
                clone.querySelectorAll('tr').forEach(r => {
                    r.removeAttribute('data-page-hidden');
                    r.removeAttribute('data-search-hidden');
                    r.style.display = '';
                });

                clone.querySelectorAll('.cb-avatar-initial').forEach(el => el.remove());

                clone.style.borderCollapse = 'collapse';
                clone.style.width = '100%';
                const cells = clone.querySelectorAll('th, td');
                cells.forEach(cell => {
                    cell.style.border = '1px solid #94a3b8';
                    cell.style.padding = '8px';
                    cell.style.fontFamily = 'Arial, sans-serif';
                });

                const titles = getDashboardTableTitles(tId, filename);
                const kpiResumo = getExportKpiMetrics(tId);

                let resumoKpiHtml = `<p style="color: #475569; font-size: 9.5pt; margin: 0 0 10px;">
                    <strong>Gerado em:</strong> ${generatedAt} &nbsp;|&nbsp; 
                    <strong>Total Registros:</strong> ${allFilterRows.length}`;
                if (kpiResumo) {
                    resumoKpiHtml += ` &nbsp;|&nbsp; <strong>Passageiros:</strong> ${kpiResumo.pax}`;
                    if (kpiResumo.mediaPax) {
                        resumoKpiHtml += ` &nbsp;|&nbsp; <strong>Média:</strong> ${kpiResumo.mediaPax}`;
                    }
                }
                resumoKpiHtml += `</p>`;

                sectionsHtml += `
                    <div style="${idx > 0 ? 'page-break-before: always; margin-top: 28px;' : ''}">
                        <h3 style="color: #0f172a; font-size: 13.5pt; margin: 0 0 4px;">Relatório contaBuzu - ${titles.mainTitle}</h3>
                        ${titles.subDesc ? `<p style="color: #64748b; font-size: 9.5pt; margin: 0 0 4px;">${titles.subDesc}</p>` : ''}
                        ${resumoKpiHtml}
                        ${clone.outerHTML}
                    </div>
                `;
            });

            const htmlContent = `
                <html xmlns:o='urn:schemas-microsoft-microsoft-com:office:office' 
                      xmlns:w='urn:schemas-microsoft-microsoft-com:office:word' 
                      xmlns='http://www.w3.org/TR/REC-html40'>
                <head>
                    <meta charset='utf-8'>
                    <title>Relatório Completo contaBuzu</title>
                    <style>
                        @page { size: landscape; margin: 12mm; }
                        body { font-family: Arial, sans-serif; margin: 20px; color: #0f172a; }
                        table { border-collapse: collapse; width: 100%; margin-top: 10px; margin-bottom: 18px; }
                        th { background-color: #f8fafc; color: #475569; font-weight: bold; font-size: 9.5pt; padding: 8px 10px; border: 1px solid #94a3b8; text-transform: uppercase; }
                        td { border: 1px solid #94a3b8; padding: 7px 9px; font-size: 9.5pt; }
                    </style>
                </head>
                <body>
                    ${sectionsHtml}
                </body>
                </html>
            `;

            const blob = new Blob(['\uFEFF' + htmlContent], { type: 'application/msword;charset=utf-8;' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.setAttribute('download', (filename || 'Relatorio_Contagens_contaBuzu') + '.doc');
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        function extractUnifiedTableDataForPDF(fallbackFilename) {
            const table = document.getElementById('tbl-t1');
            if (!table) return null;

            const allFilterRows = syncTableFooterWithAllFilteredRows('tbl-t1');
            const titles = getDashboardTableTitles('tbl-t1', fallbackFilename);
            const titleText = sanitizeTextForPDF('Relatório contaBuzu - ' + titles.mainTitle);
            const generatedAt = sanitizeTextForPDF('Gerado em: ' + new Date().toLocaleString('pt-BR'));

            const ocupHeaderEl = table.querySelector('thead .col-metric-ocup-header');
            const ocupHeaderLabel = (ocupHeaderEl ? extractCleanCellText(ocupHeaderEl, true) : 'Ocupação (%)').toUpperCase();

            const headersDef = [
                { label: 'ID', align: 'center', color: [100, 116, 139] },
                { label: 'PESQUISA', align: 'left', color: [30, 58, 138] },
                { label: 'DATA', align: 'center', color: [71, 85, 105] },
                { label: 'HORA', align: 'center', color: [71, 85, 105] },
                { label: 'EMPRESA', align: 'left', color: [71, 85, 105] },
                { label: 'LOCAL', align: 'left', color: [71, 85, 105] },
                { label: 'LINHA', align: 'left', color: [71, 85, 105] },
                { label: 'VEÍCULO', align: 'left', color: [71, 85, 105] },
                { label: 'VIAGEM', align: 'center', color: [71, 85, 105] },
                { label: 'EMBARQUE/DESEMBARQUE', align: 'center', color: [71, 85, 105] },
                { label: 'PASSAGEIROS', align: 'right', color: [29, 78, 216] },
                { label: ocupHeaderLabel || 'OCUPAÇÃO (%)', align: 'center', color: [71, 85, 105] },
                { label: 'PESQUISADOR', align: 'left', color: [71, 85, 105] },
                { label: 'FUNÇÃO / CARGO', align: 'left', color: [71, 85, 105] }
            ];

            const columnAlignments = {};
            const headerRow = headersDef.map((h, idx) => {
                columnAlignments[idx] = h.align;
                return {
                    content: sanitizeTextForPDF(h.label),
                    styles: {
                        halign: h.align,
                        textColor: h.color,
                        fillColor: [248, 250, 252],
                        fontStyle: 'bold'
                    }
                };
            });
            const head = [headerRow];
            const body = [];
            const badgeMetaMap = {};

            if (allFilterRows.length === 0) {
                body.push([{
                    content: sanitizeTextForPDF('Nenhum registro localizado para os filtros selecionados.'),
                    colSpan: headersDef.length,
                    styles: { halign: 'center', textColor: [148, 163, 184], fontStyle: 'normal' }
                }]);
            } else {
                allFilterRows.forEach(tr => {
                    const tds = tr.querySelectorAll('td');
                    if (tds.length < 12) return;

                    const rowIdx = body.length;
                    const rowData = [];

                    for (let colIdx = 0; colIdx <= 11; colIdx++) {
                        const td = tds[colIdx];
                        const txt = extractCleanCellText(td, true);
                        const halign = columnAlignments[colIdx] || 'left';

                        let textColor = parseCssColorToRgb(td.style && td.style.color ? td.style.color : '', null);
                        let fillColor = parseCssColorToRgb(td.style && td.style.backgroundColor ? td.style.backgroundColor : (td.style ? td.style.background : ''), null);

                        const fw = (td.style && td.style.fontWeight) ? parseInt(td.style.fontWeight, 10) : 400;
                        let fontStyle = (fw >= 700) ? 'bold' : 'normal';

                        const badgeSpan = td.querySelector('span[style*="background"]');
                        if (badgeSpan && !badgeSpan.classList.contains('cb-avatar-initial')) {
                            const spanColor = parseCssColorToRgb(badgeSpan.style.color, null);
                            const spanBg = parseCssColorToRgb(badgeSpan.style.backgroundColor || badgeSpan.style.background, null);
                            const spanBorder = parseCssColorToRgb(badgeSpan.style.borderColor, null);
                            if (spanColor) textColor = spanColor;
                            if (spanBg) {
                                badgeMetaMap[rowIdx + ':' + colIdx] = {
                                    bg: spanBg,
                                    border: spanBorder || spanBg,
                                    textColor: textColor || [15, 23, 42],
                                    text: txt
                                };
                            }
                            fontStyle = 'bold';
                        }

                        if (!textColor) textColor = [15, 23, 42];
                        if (!fillColor) fillColor = [255, 255, 255];

                        rowData.push({
                            content: txt,
                            styles: {
                                halign: halign,
                                textColor: textColor,
                                fillColor: fillColor,
                                fontStyle: fontStyle
                            }
                        });
                    }

                    const pesqVal = sanitizeTextForPDF(tds[10] ? extractCleanCellText(tds[10], true) : (tr.getAttribute('data-pesquisador') || ''));
                    const cargoVal = sanitizeTextForPDF(tr.getAttribute('data-cargo') || 'Pesquisador');

                    rowData.push({
                        content: pesqVal,
                        styles: {
                            halign: 'left',
                            textColor: [15, 23, 42],
                            fillColor: [255, 255, 255],
                            fontStyle: 'bold'
                        }
                    });

                    rowData.push({
                        content: cargoVal,
                        styles: {
                            halign: 'left',
                            textColor: [71, 85, 105],
                            fillColor: [255, 255, 255],
                            fontStyle: 'normal'
                        }
                    });

                    body.push(rowData);
                });
            }

            const foot = [];
            const tfoot = table.querySelector('tfoot');
            if (tfoot && allFilterRows.length > 0) {
                const lblEl  = tfoot.querySelector('.foot-label-onibus');
                const paxEl  = tfoot.querySelector('.foot-val-pax');
                const ocupEl = tfoot.querySelector('.col-metric-ocup-foot');

                foot.push([
                    {
                        content: lblEl ? extractCleanCellText(lblEl, true) : 'TOTAL GERAL:',
                        colSpan: 7,
                        styles: { halign: 'right', textColor: [15, 23, 42], fillColor: [248, 250, 252], fontStyle: 'bold' }
                    },
                    {
                        content: '-',
                        styles: { halign: 'center', textColor: [100, 116, 139], fillColor: [248, 250, 252], fontStyle: 'bold' }
                    },
                    {
                        content: paxEl ? extractCleanCellText(paxEl, true) : '0',
                        styles: { halign: 'right', textColor: [29, 78, 216], fillColor: [239, 246, 255], fontStyle: 'bold' }
                    },
                    {
                        content: ocupEl ? extractCleanCellText(ocupEl, true) : '',
                        styles: { halign: 'center', textColor: [30, 58, 138], fillColor: [239, 246, 255], fontStyle: 'bold' }
                    },
                    {
                        content: '-',
                        colSpan: 2,
                        styles: { halign: 'center', textColor: [100, 116, 139], fillColor: [248, 250, 252], fontStyle: 'bold' }
                    }
                ]);
            }

            const kpiResumo = getExportKpiMetrics('tbl-t1');
            let pdfSubtitle = generatedAt + '   |   Total de registros na tabela: ' + allFilterRows.length;
            if (kpiResumo) {
                pdfSubtitle += '   |   Passageiros: ' + kpiResumo.pax;
                if (kpiResumo.mediaPax) {
                    pdfSubtitle += '   |   Média: ' + kpiResumo.mediaPax;
                }
            }
            pdfSubtitle = sanitizeTextForPDF(pdfSubtitle);

            return {
                titles,
                titleText,
                pdfSubtitle,
                head,
                body,
                foot,
                columnAlignments,
                badgeMetaMap
            };
        }

        function extractTableDataForPDF(table, tableId, fallbackFilename) {
            if (!tableId || tableId === 'all' || /^tbl-t[1-5]$/.test(String(tableId))) {
                const unified = extractUnifiedTableDataForPDF(fallbackFilename);
                if (unified) return unified;
            }
            syncTableFooterWithAllFilteredRows(tableId);
            const titles = getDashboardTableTitles(tableId, fallbackFilename);
            const titleText = sanitizeTextForPDF('Relatório contaBuzu - ' + titles.mainTitle);
            const generatedAt = sanitizeTextForPDF('Gerado em: ' + new Date().toLocaleString('pt-BR'));

            const head = [];
            const body = [];
            const columnAlignments = {};
            const badgeMetaMap = {};

            const ths = table.querySelectorAll('thead tr th');
            if (ths.length > 0) {
                const headerRow = [];
                ths.forEach((th, idx) => {
                    const txt = extractCleanCellText(th, true).toUpperCase();
                    const inlineAlign = (th.style && th.style.textAlign) ? th.style.textAlign : '';
                    const computedAlign = inlineAlign || (window.getComputedStyle ? window.getComputedStyle(th).textAlign : '');
                    let align = 'left';
                    if (computedAlign === 'center' || /data|hora|viagem|embarque\/desembarque|ocup|m[eé]dia|total viagens/i.test(txt)) {
                        align = 'center';
                    } else if (computedAlign === 'right' || /passageiro|total pax/i.test(txt)) {
                        align = 'right';
                    }
                    columnAlignments[idx] = align;

                    const thColor = parseCssColorToRgb(th.style && th.style.color ? th.style.color : '', [71, 85, 105]);
                    headerRow.push({
                        content: txt,
                        styles: {
                            halign: align,
                            textColor: thColor,
                            fillColor: [248, 250, 252],
                            fontStyle: 'bold'
                        }
                    });
                });
                head.push(headerRow);
            }

            // Extrai TODAS as linhas do filtro (100% dos registros da tabela)
            const trs = table.querySelectorAll('tbody tr');
            trs.forEach(tr => {
                if (tr.classList.contains('dash-empty-filter-row')) return;
                const tds = tr.querySelectorAll('td');
                if (tds.length === 0) return;

                if (tds.length === 1 && tds[0].colSpan > 1) {
                    const colCount = ths.length || parseInt(tds[0].colSpan, 10) || 6;
                    body.push([{
                        content: extractCleanCellText(tds[0], true),
                        colSpan: colCount,
                        styles: { halign: 'center', textColor: [148, 163, 184], fontStyle: 'normal' }
                    }]);
                    return;
                }

                const rowIdx = body.length;
                const rowData = [];
                tds.forEach((td, colIdx) => {
                    const txt = extractCleanCellText(td, true);
                    const inlineAlign = (td.style && td.style.textAlign) ? td.style.textAlign : '';
                    const halign = inlineAlign || columnAlignments[colIdx] || 'left';

                    let textColor = parseCssColorToRgb(td.style && td.style.color ? td.style.color : '', null);
                    let fillColor = parseCssColorToRgb(td.style && td.style.backgroundColor ? td.style.backgroundColor : (td.style ? td.style.background : ''), null);

                    const fw = (td.style && td.style.fontWeight) ? parseInt(td.style.fontWeight, 10) : 400;
                    let fontStyle = (fw >= 700) ? 'bold' : 'normal';

                    const badgeSpan = td.querySelector('span[style*="background"]');
                    if (badgeSpan && !badgeSpan.classList.contains('cb-avatar-initial')) {
                        const spanColor = parseCssColorToRgb(badgeSpan.style.color, null);
                        const spanBg = parseCssColorToRgb(badgeSpan.style.backgroundColor || badgeSpan.style.background, null);
                        const spanBorder = parseCssColorToRgb(badgeSpan.style.borderColor, null);
                        if (spanColor) textColor = spanColor;
                        if (spanBg) {
                            badgeMetaMap[rowIdx + ':' + colIdx] = {
                                bg: spanBg,
                                border: spanBorder || spanBg,
                                textColor: textColor || [15, 23, 42],
                                text: txt
                            };
                        }
                        fontStyle = 'bold';
                    }

                    if (!textColor) textColor = [15, 23, 42];
                    if (!fillColor) fillColor = [255, 255, 255];

                    rowData.push({
                        content: txt,
                        styles: {
                            halign: halign,
                            textColor: textColor,
                            fillColor: fillColor,
                            fontStyle: fontStyle
                        }
                    });
                });
                body.push(rowData);
            });

            const foot = [];
            const tfoots = table.querySelectorAll('tfoot tr');
            tfoots.forEach(tr => {
                const footRow = [];
                let currentColIdx = 0;
                tr.querySelectorAll('th, td').forEach(cell => {
                    const txt = extractCleanCellText(cell, true);
                    const colspan = parseInt(cell.getAttribute('colspan') || '1', 10);
                    const inlineAlign = (cell.style && cell.style.textAlign) ? cell.style.textAlign : '';
                    const halign = inlineAlign || (colspan > 1 ? 'right' : (columnAlignments[currentColIdx] || 'center'));
                    const textColor = parseCssColorToRgb(cell.style && cell.style.color ? cell.style.color : '', [15, 23, 42]);
                    const fillColor = parseCssColorToRgb(cell.style && cell.style.backgroundColor ? cell.style.backgroundColor : (cell.style ? cell.style.background : ''), [248, 250, 252]);

                    footRow.push({
                        content: txt,
                        colSpan: colspan,
                        styles: {
                            halign: halign,
                            textColor: textColor,
                            fillColor: fillColor,
                            fontStyle: 'bold'
                        }
                    });
                    currentColIdx += colspan;
                });
                if (footRow.length > 0) foot.push(footRow);
            });

            const kpiResumo = getExportKpiMetrics(tableId);
            let pdfSubtitle = generatedAt + '   |   Total de registros na tabela: ' + body.length;
            if (kpiResumo) {
                pdfSubtitle += '   |   Passageiros: ' + kpiResumo.pax;
                if (kpiResumo.mediaPax) {
                    pdfSubtitle += '   |   Média: ' + kpiResumo.mediaPax;
                }
            }
            pdfSubtitle = sanitizeTextForPDF(pdfSubtitle);

            return {
                titles,
                titleText,
                pdfSubtitle,
                head,
                body,
                foot,
                columnAlignments,
                badgeMetaMap
            };
        }

        function renderExtractedTableToJsPDF(doc, extracted, pageHeaderMetaMap) {
            const columnStyles = {};
            Object.keys(extracted.columnAlignments).forEach(idx => {
                columnStyles[idx] = { halign: extracted.columnAlignments[idx] };
            });

            const headerMeta = {
                titleText: extracted.titleText,
                subDesc: extracted.titles.subDesc ? sanitizeTextForPDF(extracted.titles.subDesc) : '',
                pdfSubtitle: extracted.pdfSubtitle
            };

            const currentPageBefore = doc.internal.getCurrentPageInfo().pageNumber;
            pageHeaderMetaMap[currentPageBefore] = headerMeta;

            doc.autoTable({
                head: extracted.head,
                body: extracted.body,
                foot: extracted.foot.length > 0 ? extracted.foot : undefined,
                showHead: 'firstPage',
                showFoot: 'lastPage',
                pageBreak: 'auto',
                rowPageBreak: 'avoid',
                startY: 64,
                margin: { top: 28, left: 20, right: 20, bottom: 32 },
                theme: 'grid',
                styles: {
                    font: 'helvetica',
                    fontSize: 8,
                    cellPadding: { top: 5.5, bottom: 5.5, left: 5, right: 5 },
                    valign: 'middle',
                    overflow: 'linebreak',
                    lineColor: [180, 192, 208],
                    lineWidth: 0.65
                },
                headStyles: {
                    fillColor: [241, 245, 249],
                    textColor: [51, 65, 85],
                    fontStyle: 'bold',
                    fontSize: 7.6,
                    cellPadding: { top: 7, bottom: 7, left: 5, right: 5 },
                    lineColor: [148, 163, 184],
                    lineWidth: 0.8
                },
                footStyles: {
                    fillColor: [241, 245, 249],
                    textColor: [15, 23, 42],
                    fontStyle: 'bold',
                    fontSize: 8,
                    cellPadding: { top: 7.5, bottom: 7.5, left: 5, right: 5 },
                    lineColor: [100, 116, 139],
                    lineWidth: 0.9
                },
                columnStyles: columnStyles,
                willDrawCell: function(data) {
                    if (data.section === 'body') {
                        const key = data.row.index + ':' + data.column.index;
                        const badge = extracted.badgeMetaMap[key];
                        if (badge && badge.text) {
                            // Limpa o texto padrão para desenhá-lo centralizado dentro da pílula em didDrawCell
                            data.cell.text = [];
                        }
                    }
                },
                didDrawCell: function(data) {
                    const pNum = doc.internal.getCurrentPageInfo().pageNumber;
                    pageHeaderMetaMap[pNum] = headerMeta;

                    if (data.section === 'body') {
                        const key = data.row.index + ':' + data.column.index;
                        const badge = extracted.badgeMetaMap[key];
                        if (badge && badge.text) {
                            doc.setFont('helvetica', 'bold');
                            doc.setFontSize(7.4);
                            const textWidth = doc.getTextWidth(badge.text);
                            const pillW = Math.min(data.cell.width - 4, Math.max(34, textWidth + 12));
                            const pillH = Math.min(data.cell.height - 4, 14);
                            const pillX = (data.cell.styles.halign === 'center')
                                ? (data.cell.x + (data.cell.width - pillW) / 2)
                                : (data.cell.x + 5);
                            const pillY = data.cell.y + (data.cell.height - pillH) / 2;

                            doc.setFillColor(badge.bg[0], badge.bg[1], badge.bg[2]);
                            doc.setDrawColor(badge.border[0], badge.border[1], badge.border[2]);
                            doc.setLineWidth(0.6);
                            doc.roundedRect(pillX, pillY, pillW, pillH, 3.5, 3.5, 'FD');

                            doc.setTextColor(badge.textColor[0], badge.textColor[1], badge.textColor[2]);
                            const textX = pillX + (pillW - textWidth) / 2;
                            const textY = pillY + pillH / 2 + 2.5;
                            doc.text(badge.text, textX, textY);

                            // Restaura cores e espessura da grade padrão para as próximas células
                            doc.setFillColor(255, 255, 255);
                            doc.setDrawColor(180, 192, 208);
                            doc.setLineWidth(0.65);
                            doc.setTextColor(15, 23, 42);
                        }
                    }
                },
                didDrawPage: function() {
                    const pNum = doc.internal.getCurrentPageInfo().pageNumber;
                    pageHeaderMetaMap[pNum] = headerMeta;
                }
            });
        }

        function applyPdfHeadersAndFootersAllPages(doc, pageHeaderMetaMap, defaultMeta) {
            const totalPages = doc.internal.getNumberOfPages();
            const pageW = doc.internal.pageSize.getWidth();
            const pageH = doc.internal.pageSize.getHeight();

            for (let p = 1; p <= totalPages; p++) {
                doc.setPage(p);
                const meta = pageHeaderMetaMap[p] || defaultMeta;

                // Cabeçalho do documento apenas na primeira página (igual ao CSV, com um único cabeçalho no topo)
                if (p === 1) {
                    doc.setFont('helvetica', 'bold');
                    doc.setFontSize(12.5);
                    doc.setTextColor(15, 23, 42);
                    doc.text(meta.titleText, 20, 26);

                    if (meta.subDesc) {
                        doc.setFont('helvetica', 'normal');
                        doc.setFontSize(8.2);
                        doc.setTextColor(100, 116, 139);
                        doc.text(meta.subDesc, 20, 39);

                        doc.setFont('helvetica', 'bold');
                        doc.setFontSize(8);
                        doc.setTextColor(51, 65, 85);
                        doc.text(meta.pdfSubtitle, 20, 51);
                    } else {
                        doc.setFont('helvetica', 'bold');
                        doc.setFontSize(8.2);
                        doc.setTextColor(51, 65, 85);
                        doc.text(meta.pdfSubtitle, 20, 41);
                    }

                    doc.setDrawColor(180, 192, 208);
                    doc.setLineWidth(0.7);
                    doc.line(20, 56, pageW - 20, 56);
                }

                // Rodapé com numeração real (Página X de N) e aviso de continuação
                if (p < totalPages) {
                    doc.setFont('helvetica', 'italic');
                    doc.setFontSize(7.8);
                    doc.setTextColor(100, 116, 139);
                    doc.text(sanitizeTextForPDF('Continua na próxima página...'), 20, pageH - 14);
                }

                doc.setFont('helvetica', 'bold');
                doc.setFontSize(8.2);
                doc.setTextColor(71, 85, 105);
                const pageLabel = sanitizeTextForPDF('Página ' + p + ' de ' + totalPages);
                const labelW = doc.getTextWidth(pageLabel);
                doc.text(pageLabel, pageW - 20 - labelW, pageH - 14);
            }
        }

        function exportAllDashTablesToPDF(filename) {
            const allMenus = document.querySelectorAll('.export-menu-box');
            allMenus.forEach(m => m.style.display = 'none');

            const tbl = document.getElementById('tbl-t1');
            if (!tbl) return;

            try {
                if (typeof renderDashTablePagination === 'function') renderDashTablePagination('tbl-t1');
            } catch (e) {}

            const extracted = extractUnifiedTableDataForPDF(filename);
            if (!extracted) return;

            if (window.jspdf && window.jspdf.jsPDF) {
                try {
                    const { jsPDF } = window.jspdf;
                    const doc = new jsPDF({
                        orientation: 'landscape',
                        unit: 'pt',
                        format: 'a4'
                    });

                    const pageHeaderMetaMap = {};
                    const firstDefaultMeta = {
                        titleText: extracted.titleText,
                        subDesc: extracted.titles.subDesc ? sanitizeTextForPDF(extracted.titles.subDesc) : '',
                        pdfSubtitle: extracted.pdfSubtitle
                    };

                    renderExtractedTableToJsPDF(doc, extracted, pageHeaderMetaMap);
                    applyPdfHeadersAndFootersAllPages(doc, pageHeaderMetaMap, firstDefaultMeta);

                    doc.save((filename || 'Relatorio_Contagens_contaBuzu') + '.pdf');
                    return;
                } catch (err) {
                    console.warn('Falha ao exportar tabela unificada via jsPDF:', err);
                }
            }

            // MÉTODO 2 (Fallback de impressão nativo com tabela única unificada e bordas de grade visíveis)
            const clonePrint = tbl.cloneNode(true);
            clonePrint.querySelectorAll('tr.dash-empty-filter-row').forEach(r => r.remove());
            clonePrint.querySelectorAll('tr').forEach(r => {
                r.removeAttribute('data-page-hidden');
                r.removeAttribute('data-search-hidden');
                r.style.display = 'table-row';
            });
            const sectionsHtml = `
                <div>
                    <h2>${extracted.titleText}</h2>
                    ${extracted.titles.subDesc ? `<p class="desc">${extracted.titles.subDesc}</p>` : ''}
                    <p class="sub">${extracted.pdfSubtitle}</p>
                    ${clonePrint.outerHTML}
                </div>
            `;

            const printWin = window.open('', '_blank');
            if (printWin) {
                printWin.document.write(`
                    <!DOCTYPE html>
                    <html>
                    <head>
                        <meta charset="utf-8">
                        <title>${filename || 'Relatorio Completo Dashboard contaBuzu'}</title>
                        <style>
                            @page { size: landscape; margin: 10mm; }
                            body { font-family: 'Plus Jakarta Sans', 'Inter', Arial, sans-serif; margin: 0; padding: 15px; color: #0f172a; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                            h2 { text-align: left; color: #0f172a; margin: 0 0 4px; font-size: 16px; }
                            p.desc { text-align: left; color: #64748b; font-size: 11px; margin: 0 0 4px; }
                            p.sub { text-align: left; color: #475569; font-size: 11px; margin: 0 0 14px; font-weight: 600; }
                            table { width: 100%; border-collapse: collapse; font-size: 11px; page-break-inside: auto; border: 1px solid #94a3b8; }
                            thead { display: table-header-group; }
                            tfoot { display: table-row-group; }
                            tr { page-break-inside: avoid; page-break-after: auto; display: table-row !important; }
                            th, td { border: 1px solid #94a3b8 !important; padding: 6px 8px !important; }
                        </style>
                    </head>
                    <body>
                        ${sectionsHtml}
                        <script>
                            window.onload = function() {
                                window.print();
                            };
                        <\/script>
                    </body>
                    </html>
                `);
                printWin.document.close();
            }
        }
        window.exportAllDashTablesToPDF = exportAllDashTablesToPDF;

        function exportToPDF(tableId, filename) {
            if (!tableId || tableId === 'all' || /^tbl-t[1-5]$/.test(String(tableId))) {
                exportAllDashTablesToPDF(filename || 'Relatorio_Contagens_contaBuzu');
                return;
            }
            const table = document.getElementById(tableId);
            if (!table) return;

            const extracted = extractTableDataForPDF(table, tableId, filename);

            // MÉTODO 1: jsPDF + autoTable multi-página fiel ao layout da tabela do Dashboard com linhas de grade
            if (window.jspdf && window.jspdf.jsPDF) {
                try {
                    const { jsPDF } = window.jspdf;
                    const doc = new jsPDF({
                        orientation: 'landscape',
                        unit: 'pt',
                        format: 'a4'
                    });

                    const pageHeaderMetaMap = {};
                    const defaultMeta = {
                        titleText: extracted.titleText,
                        subDesc: extracted.titles.subDesc ? sanitizeTextForPDF(extracted.titles.subDesc) : '',
                        pdfSubtitle: extracted.pdfSubtitle
                    };

                    renderExtractedTableToJsPDF(doc, extracted, pageHeaderMetaMap);
                    applyPdfHeadersAndFootersAllPages(doc, pageHeaderMetaMap, defaultMeta);

                    doc.save(filename + '.pdf');
                    return;
                } catch (err) {
                    console.warn('Falha no jsPDF autoTable, aplicando fallback:', err);
                }
            }

            // MÉTODO 2: Fallback com janela de impressão nativa do navegador (@page landscape) exibindo 100% das linhas e bordas
            const clonePrint = table.cloneNode(true);
            clonePrint.querySelectorAll('tr[data-search-hidden="true"], tr.dash-empty-filter-row').forEach(r => r.remove());
            clonePrint.querySelectorAll('tr').forEach(r => {
                r.removeAttribute('data-page-hidden');
                r.style.display = 'table-row';
            });

            const printWin = window.open('', '_blank');
            if (printWin) {
                printWin.document.write(`
                    <!DOCTYPE html>
                    <html>
                    <head>
                        <meta charset="utf-8">
                        <title>${extracted.titleText}</title>
                        <style>
                            @page { size: landscape; margin: 10mm; }
                            body { font-family: 'Plus Jakarta Sans', 'Inter', Arial, sans-serif; margin: 0; padding: 15px; color: #0f172a; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                            h2 { text-align: left; color: #0f172a; margin: 0 0 4px; font-size: 16px; }
                            p.desc { text-align: left; color: #64748b; font-size: 11px; margin: 0 0 4px; }
                            p.sub { text-align: left; color: #475569; font-size: 11px; margin: 0 0 14px; font-weight: 600; }
                            table { width: 100%; border-collapse: collapse; font-size: 11px; page-break-inside: auto; border: 1px solid #94a3b8; }
                            thead { display: table-header-group; }
                            tfoot { display: table-row-group; }
                            tr { page-break-inside: avoid; page-break-after: auto; display: table-row !important; }
                            th, td { border: 1px solid #94a3b8 !important; padding: 6px 8px !important; }
                        </style>
                    </head>
                    <body>
                        <h2>${extracted.titleText}</h2>
                        ${extracted.titles.subDesc ? `<p class="desc">${extracted.titles.subDesc}</p>` : ''}
                        <p class="sub">${extracted.pdfSubtitle}</p>
                        ${clonePrint.outerHTML}
                        <script>
                            window.onload = function() {
                                window.print();
                            };
                        <\/script>
                    </body>
                    </html>
                `);
                printWin.document.close();
            }
        }
        window.exportToPDF = exportToPDF;

        // =============================================================================
        // MOTOR DE SELEÇÃO COM BUSCA E DIGITAÇÃO INTELIGENTE (CASE & ACCENT INSENSITIVE)
        // =============================================================================
        function cbFoldChar(c) {
            return c.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
        }

        function cbFoldString(str) {
            return Array.from(str || '').map(cbFoldChar).join('');
        }

        function cbEscapeHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function cbHighlightMatches(text, query) {
            if (!query || !query.trim()) return cbEscapeHtml(text);
            const words = query.trim().split(/\s+/).filter(Boolean);
            if (!words.length) return cbEscapeHtml(text);

            const foldedText = cbFoldString(text);
            const textChars = Array.from(text);
            const mask = new Array(textChars.length).fill(false);

            words.forEach(function(w) {
                const foldedWord = cbFoldString(w);
                if (!foldedWord) return;
                let pos = 0;
                while ((pos = foldedText.indexOf(foldedWord, pos)) !== -1) {
                    for (let k = 0; k < foldedWord.length; k++) {
                        if (pos + k < mask.length) mask[pos + k] = true;
                    }
                    pos += 1;
                }
            });

            let result = '';
            let inMark = false;
            for (let i = 0; i < textChars.length; i++) {
                const ch = cbEscapeHtml(textChars[i]);
                if (mask[i] && !inMark) {
                    result += '<mark class="cb-search-highlight">';
                    inMark = true;
                } else if (!mask[i] && inMark) {
                    result += '</mark>';
                    inMark = false;
                }
                result += ch;
            }
            if (inMark) result += '</mark>';
            return result;
        }

        function initSearchableSelect(selectEl) {
            if (!selectEl || selectEl.dataset.searchableInitialized === 'true') return;
            selectEl.dataset.searchableInitialized = 'true';

            const isRequired = selectEl.hasAttribute('required') || selectEl.getAttribute('data-required') === 'true';
            const placeholder = (selectEl.getAttribute('data-placeholder') || 'Digite para pesquisar...').trim();
            const maxLen = selectEl.getAttribute('data-maxlength') ? parseInt(selectEl.getAttribute('data-maxlength'), 10) : null;

            // Ocultar select original para manter o valor no formulário
            selectEl.classList.add('cb-select-hidden');
            if (isRequired) {
                selectEl.removeAttribute('required');
                selectEl.setAttribute('data-required', 'true');
            }

            // Criar container do componente
            const container = document.createElement('div');
            container.className = 'cb-searchable-container';

            container.innerHTML = `
                <div class="cb-searchable-control">
                    <input type="text" class="cb-searchable-input" autocomplete="off" spellcheck="false" placeholder="${cbEscapeHtml(placeholder)}" />
                    <div class="cb-searchable-actions">
                        <button type="button" class="cb-searchable-clear" title="Limpar seleção">&times;</button>
                        <span class="cb-searchable-arrow" title="Abrir opções">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="6 9 12 15 18 9"></polyline>
                            </svg>
                        </span>
                    </div>
                </div>
                <div class="cb-searchable-error-msg">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                    <span>Por favor, selecione uma opção válida da lista.</span>
                </div>
                <div class="cb-searchable-dropdown" style="display: none;">
                    <div class="cb-searchable-status">
                        <span>Opções disponíveis</span>
                        <span class="cb-searchable-count">0 opções</span>
                    </div>
                    <div class="cb-searchable-list" role="listbox"></div>
                </div>
            `;

            selectEl.parentNode.insertBefore(container, selectEl);
            container.appendChild(selectEl);

            const control = container.querySelector('.cb-searchable-control');
            const input = container.querySelector('.cb-searchable-input');
            const clearBtn = container.querySelector('.cb-searchable-clear');
            const arrowBtn = container.querySelector('.cb-searchable-arrow');
            const dropdown = container.querySelector('.cb-searchable-dropdown');
            const listEl = container.querySelector('.cb-searchable-list');
            const countEl = container.querySelector('.cb-searchable-count');

            let activeIndex = -1;
            let visibleItems = [];

            function getItems() {
                const items = [];
                Array.from(selectEl.options).forEach(function(opt) {
                    const val = opt.value;
                    const text = opt.textContent.trim();
                    if (val === '' && (text.startsWith('--') || text === '')) return;
                    items.push({
                        value: val,
                        text: text,
                        selected: opt.selected,
                        disabled: opt.disabled
                    });
                });
                return items;
            }

            function renderList(query) {
                const allItems = getItems();
                const words = (query || '').trim().split(/\s+/).filter(Boolean);

                visibleItems = allItems.filter(function(item) {
                    if (words.length === 0) return true;
                    const foldedItemText = cbFoldString(item.text);
                    return words.every(function(w) {
                        return foldedItemText.indexOf(cbFoldString(w)) !== -1;
                    });
                });

                countEl.textContent = `${visibleItems.length} de ${allItems.length}`;
                listEl.innerHTML = '';
                activeIndex = -1;

                if (visibleItems.length === 0) {
                    listEl.innerHTML = `
                        <div class="cb-searchable-empty">
                            <div>Nenhum resultado para "<strong>${cbEscapeHtml(query)}</strong>"</div>
                            <div style="font-size: 0.78rem; opacity: 0.8; margin-top: 3px;">Tente digitar outro nome, número ou limpe o campo.</div>
                        </div>
                    `;
                    return;
                }

                visibleItems.forEach(function(item, idx) {
                    const isSelected = String(item.value) === String(selectEl.value);
                    const itemEl = document.createElement('div');
                    itemEl.className = 'cb-searchable-item' + (isSelected ? ' is-selected' : '');
                    itemEl.setAttribute('role', 'option');
                    itemEl.setAttribute('data-index', idx);
                    itemEl.setAttribute('data-value', item.value);

                    const highlighted = cbHighlightMatches(item.text, query);
                    itemEl.innerHTML = `
                        <span class="cb-searchable-item-text">${highlighted}</span>
                        ${isSelected ? '<span class="cb-searchable-item-check" title="Selecionado">✓</span>' : ''}
                    `;

                    itemEl.addEventListener('mousedown', function(e) {
                        e.preventDefault();
                        selectOption(item);
                    });

                    listEl.appendChild(itemEl);
                });
            }

            function openDropdown() {
                document.querySelectorAll('.cb-searchable-container.is-open').forEach(function(other) {
                    if (other !== container) {
                        other.classList.remove('is-open', 'is-focused');
                        const dd = other.querySelector('.cb-searchable-dropdown');
                        if (dd) dd.style.display = 'none';
                    }
                });

                container.classList.add('is-open', 'is-focused');
                dropdown.style.display = 'block';
                renderList(input.value);

                setTimeout(function() {
                    const selectedEl = listEl.querySelector('.cb-searchable-item.is-selected');
                    if (selectedEl) {
                        selectedEl.scrollIntoView({ block: 'nearest' });
                    }
                }, 30);
            }

            function closeDropdown() {
                container.classList.remove('is-open');
                dropdown.style.display = 'none';
                activeIndex = -1;
                syncInputWithSelect();
            }

            function selectOption(item) {
                selectEl.value = item ? item.value : '';
                syncInputWithSelect();
                closeDropdown();
                container.classList.remove('cb-has-error');

                const event = new Event('change', { bubbles: true });
                selectEl.dispatchEvent(event);
            }

            function syncInputWithSelect() {
                const currentVal = selectEl.value;
                const selectedOpt = Array.from(selectEl.options).find(function(o) {
                    return String(o.value) === String(currentVal) && o.value !== '';
                });

                if (selectedOpt) {
                    input.removeAttribute('maxlength');
                    input.value = selectedOpt.textContent.trim();
                    clearBtn.style.display = 'flex';
                } else {
                    if (maxLen) input.setAttribute('maxlength', maxLen);
                    input.value = '';
                    clearBtn.style.display = 'none';
                }
            }

            input.addEventListener('focus', function() {
                container.classList.add('is-focused');
                openDropdown();
                if (maxLen) input.setAttribute('maxlength', maxLen);
                if (input.value) {
                    input.select();
                }
            });

            input.addEventListener('input', function() {
                container.classList.remove('cb-has-error');
                if (maxLen && input.value.length > maxLen) {
                    input.value = input.value.slice(0, maxLen);
                }
                if (!container.classList.contains('is-open')) {
                    openDropdown();
                } else {
                    renderList(input.value);
                }
                if (input.value.trim() !== '') {
                    clearBtn.style.display = 'flex';
                } else {
                    if (!selectEl.value) clearBtn.style.display = 'none';
                }
            });

            input.addEventListener('keydown', function(e) {
                if (!container.classList.contains('is-open')) {
                    if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter') {
                        e.preventDefault();
                        openDropdown();
                        return;
                    }
                }

                const items = listEl.querySelectorAll('.cb-searchable-item');
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (items.length === 0) return;
                    activeIndex = (activeIndex + 1) % items.length;
                    highlightItem(items, activeIndex);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (items.length === 0) return;
                    activeIndex = (activeIndex - 1 + items.length) % items.length;
                    highlightItem(items, activeIndex);
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    if (activeIndex >= 0 && activeIndex < visibleItems.length) {
                        selectOption(visibleItems[activeIndex]);
                    } else if (visibleItems.length === 1) {
                        selectOption(visibleItems[0]);
                    } else {
                        closeDropdown();
                    }
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    closeDropdown();
                } else if (e.key === 'Tab') {
                    closeDropdown();
                }
            });

            function highlightItem(items, index) {
                items.forEach(function(el, i) {
                    if (i === index) {
                        el.classList.add('is-active');
                        el.scrollIntoView({ block: 'nearest' });
                    } else {
                        el.classList.remove('is-active');
                    }
                });
            }

            clearBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                selectOption(null);
                if (maxLen) input.setAttribute('maxlength', maxLen);
                openDropdown();
                input.focus();
            });

            arrowBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                if (container.classList.contains('is-open')) {
                    closeDropdown();
                } else {
                    input.focus();
                    openDropdown();
                }
            });

            control.addEventListener('click', function(e) {
                if (e.target !== clearBtn && e.target !== arrowBtn && e.target !== input) {
                    input.focus();
                    if (!container.classList.contains('is-open')) {
                        openDropdown();
                    }
                }
            });

            selectEl.addEventListener('change', function() {
                syncInputWithSelect();
            });

            syncInputWithSelect();
        }

        // Fechar dropdowns ao clicar fora
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.cb-searchable-container')) {
                document.querySelectorAll('.cb-searchable-container.is-open').forEach(function(cont) {
                    cont.classList.remove('is-open', 'is-focused');
                    const dd = cont.querySelector('.cb-searchable-dropdown');
                    if (dd) dd.style.display = 'none';
                    const sel = cont.querySelector('select');
                    const inp = cont.querySelector('.cb-searchable-input');
                    const clr = cont.querySelector('.cb-searchable-clear');
                    if (sel && inp) {
                        const curVal = sel.value;
                        const opt = Array.from(sel.options).find(function(o) { return String(o.value) === String(curVal) && o.value !== ''; });
                        if (opt) {
                            inp.value = opt.textContent.trim();
                            if (clr) clr.style.display = 'flex';
                        } else {
                            inp.value = '';
                            if (clr) clr.style.display = 'none';
                        }
                    }
                });
            }
        });

        // Limpeza e redefinição de todas as seleções obrigatórias para um estado totalmente limpo
        function limparTodasSelecoesObrigatorias() {
            const formInit = document.getElementById('form-iniciar-contagem');
            if (!formInit) return;

            // 1. Limpar storage legado
            try {
                localStorage.removeItem('cb_last_idLinha');
                localStorage.removeItem('cb_last_idVeiculo');
                localStorage.removeItem('cb_last_idLocal');
                localStorage.removeItem('cb_last_tipoOperacao');
            } catch (e) {}

            // 2. Limpar selects e inputs de linha e local
            const selLinha = document.getElementById('select_idLinha');
            if (selLinha) {
                selLinha.value = '';
                selLinha.selectedIndex = 0;
            }
            const selLocal = document.getElementById('select_idLocal');
            if (selLocal) {
                selLocal.value = '';
                selLocal.selectedIndex = 0;
            }

            // 3. Limpar inputs de sentido, tipoOperacao, tipoContagem, condicaoTempo, tipoTransporte
            if (formInit.elements['sentido']) formInit.elements['sentido'].value = '';
            if (formInit.elements['tipoOperacao']) formInit.elements['tipoOperacao'].value = '';
            if (formInit.elements['tipoContagem']) formInit.elements['tipoContagem'].value = '';
            if (formInit.elements['condicaoTempo']) formInit.elements['condicaoTempo'].value = '';
            if (formInit.elements['tipoTransporte']) formInit.elements['tipoTransporte'].value = '';
            if (formInit.elements['idVeiculo']) formInit.elements['idVeiculo'].value = '';
            if (formInit.elements['veiculosSelecionados']) formInit.elements['veiculosSelecionados'].value = '';

            // 4. Remover classe active de todos os botões/chips
            document.querySelectorAll('#form-iniciar-contagem .chip-btn').forEach(function(btn) {
                btn.classList.remove('active', 'chip-blue', 'chip-purple', 'chip-green', 'chip-navy');
                btn.disabled = false;
                btn.style.opacity = '';
                btn.style.cursor = '';
                btn.title = '';
            });

            // 5. Limpar o texto dos inputs pesquisáveis customizados
            document.querySelectorAll('#form-iniciar-contagem .cb-searchable-container').forEach(function(cont) {
                const inp = cont.querySelector('.cb-searchable-input');
                const clr = cont.querySelector('.cb-searchable-clear');
                if (inp) inp.value = '';
                if (clr) clr.style.display = 'none';
                cont.classList.remove('cb-has-error');
            });

            // 7. Atualizar status do botão iniciar
            if (typeof atualizarBotaoIniciar === 'function') {
                atualizarBotaoIniciar();
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            if (typeof initSearchableSelect === 'function') {
                document.querySelectorAll('.cb-searchable-select').forEach(initSearchableSelect);
            }

            // Monitora mudanças no formulário para manter o botão sempre sincronizado
            const formInit = document.getElementById('form-iniciar-contagem');
            if (formInit) {
                formInit.querySelectorAll('input, select').forEach(function(el) {
                    el.addEventListener('change', function() {
                        if (typeof atualizarBotaoIniciar === 'function') {
                            atualizarBotaoIniciar();
                        }
                    });
                });

                formInit.addEventListener('change', function() {
                    if (typeof atualizarBotaoIniciar === 'function') {
                        atualizarBotaoIniciar();
                    }
                });
            }

            // Se o pesquisador já tem pesquisa selecionada ao carregar, dispara a liberação
            const selPesq = document.getElementById('select_idPesquisa');
            if (selPesq && selPesq.value && typeof aoMudarPesquisaSelecionada === 'function') {
                aoMudarPesquisaSelecionada(selPesq.value);
            }

            // Validação inicial do formulário para bloquear/liberar o botão
            if (typeof atualizarBotaoIniciar === 'function') {
                atualizarBotaoIniciar();
            }

            // Inicializar a paginação da tabela de histórico de contagens
            if (typeof renderHistoryPage === 'function') {
                renderHistoryPage();
            }

            // Inicializar a paginação das tabelas do dashboard
            if (typeof initDashTablesPagination === 'function') {
                initDashTablesPagination();
            }

            const urlParams = new URLSearchParams(window.location.search);
            const isVisaoGraficos = <?php echo ($visaoAtiva === 'graficos') ? 'true' : 'false'; ?>;
            if (isVisaoGraficos || urlParams.has('data_inicio') || urlParams.has('data_fim') || urlParams.has('hora_inicio') || urlParams.has('hora_fim') || urlParams.has('idEmpresa') || urlParams.has('idLinha') || urlParams.has('idVeiculo') || urlParams.has('idLocal') || urlParams.has('tipoOperacao') || urlParams.has('idUsuario') || urlParams.get('tab') === 'historico') {
                const histBtn = document.getElementById('btn-tab-historico');
                if (histBtn) switchUserTab('tab-historico', histBtn);
            }
            if (isVisaoGraficos && typeof resetarEstadoGraficos === 'function') {
                resetarEstadoGraficos();
            }

            // Sincronizar resumo de turno no mobile ao alterar select
            [['select_iniciar_turno', 'select_iniciar_turno_mobile'], ['select_iniciar_turno_gerente', 'select_iniciar_turno_mobile_gerente']].forEach(function(pair) {
                const selTurnoInit = document.getElementById(pair[0]);
                if (selTurnoInit) {
                    selTurnoInit.addEventListener('change', function() {
                        const selTurnoMobile = document.getElementById(pair[1]);
                        if (selTurnoMobile) selTurnoMobile.value = this.value;
                    });
                }
            });

            var alerts = document.querySelectorAll('.alert');
            alerts.forEach(function(alertEl) {
                setTimeout(function() {
                    alertEl.classList.add('fade-out');
                    setTimeout(function() {
                        alertEl.style.display = 'none';
                    }, 500);
                }, 2200);
            });
        });
    </script>

    <!-- Menu Hamburguer Slide-Out (Drawer Mobile na Raiz do Body) -->
    <div class="cb-mobile-backdrop cb-mobile-only" id="cb-mobile-backdrop" onclick="closeMobileDrawer()"></div>
    <aside class="cb-mobile-drawer cb-mobile-only" id="cb-mobile-drawer" aria-label="Menu Mobile">
        <div class="cb-drawer-header">
            <div class="cb-drawer-user">
                <div class="user-avatar">
                    <?php echo htmlspecialchars($initials); ?>
                </div>
                <div class="user-info">
                    <h3><?php echo htmlspecialchars($loggedNome); ?></h3>
                    <p>@<?php echo htmlspecialchars($loggedLogin); ?> • <?php echo $roleLabel; ?></p>
                </div>
            </div>
            <button type="button" class="cb-drawer-close" onclick="closeMobileDrawer()" aria-label="Fechar Menu">&times;</button>
        </div>

        <div class="cb-drawer-clock-row">
            <div class="cb-clock-left">
                <span class="pulse-dot" style="width: 8px; height: 8px; background: #22c55e; border-radius: 50%; display: inline-block;"></span>
                <span id="realtime-clock-drawer"><?php echo date('H:i:s'); ?></span>
            </div>
            <button type="button" onclick="toggleDateInClock()" id="btn-toggle-date-drawer" style="background: #fee2e2; border: 1px solid #fecaca; border-radius: 6px; padding: 4px 9px; font-size: 0.72rem; cursor: pointer; color: #991b1b; font-weight: 700;">
                📅 Data: OFF
            </button>
        </div>

        <div class="cb-drawer-section-label">Navegação Principal</div>
        <nav class="cb-drawer-nav">
            <?php if (!$isVisualizador && !$isSupervisor): ?>
            <button type="button" class="cb-drawer-nav-item <?php echo !$isDashActiveTab ? 'active' : ''; ?>" data-tab-target="tab-contador" onclick="switchUserTab('tab-contador', document.getElementById('btn-tab-contador')); closeMobileDrawer();">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                    </svg>
                    <span>Painel de Contagem</span>
                </span>
                <?php if ($sessaoAtiva): ?>
                    <span class="cb-drawer-badge" style="background: #dcfce7; color: #15803d;">Ativa</span>
                <?php endif; ?>
            </button>
            <?php endif; ?>

            <button type="button" class="cb-drawer-nav-item <?php echo $isDashActiveTab ? 'active' : ''; ?>" data-tab-target="tab-historico" onclick="switchUserTab('tab-historico', document.getElementById('btn-tab-historico')); closeMobileDrawer();">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
                    </svg>
                    <span>Dashboard</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $totalSessoesUsuario; ?></span>
            </button>

            <?php if ($isGerente || $isAdmin): ?>
            <a href="painel_pesquisas.php" class="cb-drawer-nav-item" style="text-decoration: none;">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25Z" />
                    </svg>
                    <span>Ver Pesquisas</span>
                </span>
            </a>
            <?php endif; ?>

            <?php if ($isAdmin): ?>
            <a href="admin_panel.php" class="cb-drawer-nav-item cb-drawer-admin" style="text-decoration: none;">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6h9.75M10.5 6a1.5 1.5 0 1 1-3 0m3 0a1.5 1.5 0 1 0-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-3.75 0H7.5" />
                    </svg>
                    <span>Painel Admin</span>
                </span>
            </a>
            <?php endif; ?>
        </nav>

        <div class="cb-drawer-footer">
            <a href="logout.php" class="cb-drawer-nav-item cb-drawer-logout" style="text-decoration: none;">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15M12 9l-3 3m0 0 3 3m-3-3h12.75" />
                    </svg>
                    <span>Sair</span>
                </span>
            </a>
        </div>
    </aside>

    <!-- Barra Inferior Mobile -->
    <nav class="cb-mobile-bottom-nav cb-mobile-only" aria-label="Navegação Mobile">
        <?php if (!$isVisualizador && !$isSupervisor): ?>
        <button type="button" class="cb-bottom-nav-btn <?php echo !$isDashActiveTab ? 'active' : ''; ?>" data-tab-target="tab-contador" onclick="switchUserTab('tab-contador', document.getElementById('btn-tab-contador'))">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
            </svg>
            <span>Contagem</span>
        </button>
        <?php endif; ?>
        <button type="button" class="cb-bottom-nav-btn <?php echo $isDashActiveTab ? 'active' : ''; ?>" data-tab-target="tab-historico" onclick="switchUserTab('tab-historico', document.getElementById('btn-tab-historico'))">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
            </svg>
            <span>Dashboard</span>
        </button>
    </nav>

    <script>
        // ==========================================
        // GERENTE: CONTROLE DO FORMULÁRIO DE CRIAÇÃO DE PESQUISA
        // PESQUISADOR: LIBERAÇÃO DE CAMPOS E FILTRO ESTRITO DE LINHAS/LOCAIS
        // DASHBOARD: ALTERNÂNCIA DE VISÃO NORMAL VS POR PESQUISA
        // ==========================================
        const cbPesquisasMap = <?php echo json_encode($pesquisasDetalhadasMap ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        function cbAlternarModoPainelAdmin(modo) {
            const wrapGer = document.getElementById('admin-wrap-criar-pesquisa');
            const wrapPes = document.getElementById('admin-wrap-iniciar-contagem');
            const btnGer = document.getElementById('btn-admin-modo-gerente');
            const btnPes = document.getElementById('btn-admin-modo-pesquisador');
            const isPesq = (modo === 'pesquisador');

            if (wrapGer) wrapGer.style.display = isPesq ? 'none' : 'block';
            if (wrapPes) wrapPes.style.display = isPesq ? 'block' : 'none';

            if (btnGer) {
                btnGer.style.background = isPesq ? '#ffffff' : '#0054A6';
                btnGer.style.color = isPesq ? '#475569' : '#ffffff';
                btnGer.style.borderColor = isPesq ? '#cbd5e1' : '#0054A6';
            }
            if (btnPes) {
                btnPes.style.background = isPesq ? '#15803d' : '#ffffff';
                btnPes.style.color = isPesq ? '#ffffff' : '#475569';
                btnPes.style.borderColor = isPesq ? '#15803d' : '#cbd5e1';
            }

            if (!isPesq && typeof fecharPopupSelecoesPendentes === 'function') {
                fecharPopupSelecoesPendentes();
            }
        }

        function cbSelectGerenteViagem(val, el) {
            const inp = document.getElementById('gerente_input_viagem');
            if (inp) inp.value = val || '';

            ['gerente-chip-viagem-ida', 'gerente-chip-viagem-volta', 'gerente-chip-viagem-livre'].forEach(function(id) {
                const btn = document.getElementById(id);
                if (btn) btn.classList.remove('active', 'chip-blue');
            });
            if (el) {
                el.classList.add('active', 'chip-blue');
            }
        }

        function cbSelectGerenteModoContagem(val, el) {
            const inp = document.getElementById('gerente_input_modoContagem');
            if (inp) inp.value = (val === 'percentual') ? 'percentual' : 'livre';
            ['gerente-chip-modo-livre', 'gerente-chip-modo-percentual'].forEach(function(id) {
                const btn = document.getElementById(id);
                if (btn) btn.classList.remove('active', 'chip-blue');
            });
            if (el) el.classList.add('active', 'chip-blue');
        }

        function cbSelectGerenteTransp(val, el) {
            const inp = document.getElementById('gerente_input_tipoTransporte');
            if (inp) inp.value = val || 'stco';

            ['gerente-chip-transp-stco', 'gerente-chip-transp-brt', 'gerente-chip-transp-stec'].forEach(function(id) {
                const btn = document.getElementById(id);
                if (btn) btn.classList.remove('active', 'chip-blue');
            });
            if (el) {
                el.classList.add('active', 'chip-blue');
            }

            if (typeof veiculosSelecionadosState !== 'undefined' && veiculosSelecionadosState.length > 0 && typeof veiculoCorrespondeTipoTransporte === 'function') {
                const antes = veiculosSelecionadosState.length;
                veiculosSelecionadosState = veiculosSelecionadosState.filter(function(v) {
                    return veiculoCorrespondeTipoTransporte(v.prefixo, val);
                });
                if (veiculosSelecionadosState.length !== antes && typeof aplicarAlteracaoVeiculos === 'function') {
                    aplicarAlteracaoVeiculos('Veículos incompatíveis com ' + String(val).toUpperCase() + ' foram removidos da seleção.');
                }
            }
        }

        function cbSelecionarModoVeiculoGerente(modo) {
            const radioReg = document.getElementById('gerente_radio_modo_registrar');
            const radioNao = document.getElementById('gerente_radio_modo_nao_informado');
            const cardReg = document.getElementById('gerente-card-modo-registrar');
            const cardNao = document.getElementById('gerente-card-modo-nao-informado');
            const boxReg = document.getElementById('box-gerente-veiculo-registrar');
            const boxNao = document.getElementById('box-gerente-veiculo-nao-informado');
            const badgeCnt = document.getElementById('badge-contador-veiculos');

            if (modo === 'registrar') {
                if (radioReg) radioReg.checked = true;
                if (radioNao) radioNao.checked = false;
                if (cardReg) {
                    cardReg.style.borderColor = '#2563eb';
                    cardReg.style.background = '#eff6ff';
                }
                if (cardNao) {
                    cardNao.style.borderColor = '#cbd5e1';
                    cardNao.style.background = '#ffffff';
                }
                if (boxReg) boxReg.style.display = 'block';
                if (boxNao) boxNao.style.display = 'none';
                if (badgeCnt) badgeCnt.style.display = 'inline-block';
                if (typeof openModalVeiculos === 'function') {
                    openModalVeiculos();
                }
            } else {
                if (radioReg) radioReg.checked = false;
                if (radioNao) radioNao.checked = true;
                if (cardReg) {
                    cardReg.style.borderColor = '#cbd5e1';
                    cardReg.style.background = '#ffffff';
                }
                if (cardNao) {
                    cardNao.style.borderColor = '#2563eb';
                    cardNao.style.background = '#eff6ff';
                }
                if (boxReg) boxReg.style.display = 'none';
                if (boxNao) boxNao.style.display = 'block';
                if (badgeCnt) badgeCnt.style.display = 'none';
                veiculosSelecionadosState = [];
                if (typeof renderVeiculosChips === 'function') renderVeiculosChips();
                if (typeof atualizarInputsVeiculos === 'function') atualizarInputsVeiculos();
            }
        }

        function cbFiltrarOpcoesGerente(boxId, termo) {
            const box = document.getElementById(boxId);
            if (!box) return;
            const q = String(termo || '').trim().toLowerCase();
            box.querySelectorAll('.cb-gerente-chk-item').forEach(function(lbl) {
                const txt = (lbl.textContent || '').toLowerCase();
                lbl.style.display = (q === '' || txt.indexOf(q) !== -1) ? 'flex' : 'none';
            });
        }

        function aoMudarPesquisaSelecionada(idPesq) {
            const bloco = document.getElementById('bloco-campos-pesquisador');
            const selLinha = document.getElementById('select_idLinha');
            const selLocal = document.getElementById('select_idLocal');
            const infoBox = document.getElementById('info-pesquisa-selecionada');
            const inpTransp = document.getElementById('input_tipoTransporte');
            const inpSentido = document.getElementById('input_sentido');
            const pKey = String(idPesq || '').trim();
            const pesq = (cbPesquisasMap && pKey !== '') ? cbPesquisasMap[pKey] : null;

            if (!pesq) {
                if (bloco) {
                    bloco.style.opacity = '0.45';
                    bloco.style.pointerEvents = 'none';
                    bloco.style.filter = 'grayscale(0.2)';
                }
                if (selLinha) {
                    selLinha.innerHTML = '<option value="">-- Selecione primeiro a pesquisa --</option>';
                    selLinha.value = '';
                }
                if (selLocal) {
                    selLocal.innerHTML = '<option value="">-- Selecione primeiro a pesquisa --</option>';
                    selLocal.value = '';
                }
                if (infoBox) {
                    infoBox.style.display = 'none';
                    infoBox.innerHTML = '';
                }
                const boxVeicStatus = document.getElementById('box-veiculo-status-pesquisador');
                if (boxVeicStatus) {
                    boxVeicStatus.style.display = 'none';
                    boxVeicStatus.innerHTML = '';
                }
                if (inpTransp) inpTransp.value = '';
                if (inpSentido) inpSentido.value = '';
                if (typeof atualizarBotaoIniciar === 'function') {
                    atualizarBotaoIniciar();
                }
                return;
            }

            if (bloco) {
                bloco.style.opacity = '1';
                bloco.style.pointerEvents = 'auto';
                bloco.style.filter = 'none';
                const inpTipoOp = document.getElementById('input_tipoOperacao');
                const isDesemb = inpTipoOp && inpTipoOp.value === 'desembarque';
                bloco.querySelectorAll('select, input, button').forEach(function(ctrl) {
                    if (ctrl.id === 'chip-quantidade' && isDesemb) {
                        ctrl.disabled = true;
                    } else {
                        ctrl.disabled = false;
                    }
                });
            }

            if (selLinha) {
                const linhas = Array.isArray(pesq.linhas) ? pesq.linhas : [];
                let optHtml = (linhas.length !== 1) ? '<option value="">-- Selecione a Linha da Pesquisa --</option>' : '';
                linhas.forEach(function(l) {
                    const num = l.numero ? String(l.numero) : ('Linha #' + l.idLinha);
                    const desc = l.descricao ? (' - ' + String(l.descricao)) : '';
                    optHtml += '<option value="' + String(l.idLinha) + '"' + (linhas.length === 1 ? ' selected' : '') + '>' + escapeHtml(num + desc) + '</option>';
                });
                selLinha.innerHTML = optHtml || '<option value="">Nenhuma linha vinculada</option>';
                if (linhas.length === 1) {
                    selLinha.value = String(linhas[0].idLinha);
                }
            }

            if (selLocal) {
                const locais = Array.isArray(pesq.locais) ? pesq.locais : [];
                let locHtml = (locais.length !== 1) ? '<option value="">-- Selecione o Local da Pesquisa --</option>' : '';
                locais.forEach(function(loc) {
                    const nm = loc.local ? String(loc.local) : ('Local #' + loc.idLocal);
                    locHtml += '<option value="' + String(loc.idLocal) + '"' + (locais.length === 1 ? ' selected' : '') + '>' + escapeHtml(nm) + '</option>';
                });
                selLocal.innerHTML = locHtml || '<option value="">Nenhum local vinculado</option>';
                if (locais.length === 1) {
                    selLocal.value = String(locais[0].idLocal);
                }
            }

            const isModoPercPesq = (String(pesq.modoContagem || 'livre').toLowerCase().trim() === 'percentual');
            window.cbPesquisaModoPercentualTravado = isModoPercPesq;
            const chipPercPesq = document.getElementById('chip-percentual');
            const chipQtdPesq  = document.getElementById('chip-quantidade');
            const inpTipoContPesq = document.getElementById('input_tipoContagem');
            if (isModoPercPesq) {
                if (inpTipoContPesq) inpTipoContPesq.value = 'percentual';
                if (chipPercPesq) chipPercPesq.classList.add('active', 'chip-purple');
                if (chipQtdPesq) {
                    chipQtdPesq.classList.remove('active', 'chip-purple');
                    chipQtdPesq.disabled = true;
                    chipQtdPesq.style.opacity = '0.45';
                    chipQtdPesq.style.cursor = 'not-allowed';
                    chipQtdPesq.title = 'Esta pesquisa é exclusivamente percentual';
                }
            } else {
                const inpTipoOpCur = document.getElementById('input_tipoOperacao');
                const isDesembCur = inpTipoOpCur && inpTipoOpCur.value === 'desembarque';
                if (chipQtdPesq && !isDesembCur) {
                    chipQtdPesq.disabled = false;
                    chipQtdPesq.style.opacity = '';
                    chipQtdPesq.style.cursor = '';
                    chipQtdPesq.title = '';
                }
            }

            const tipoTranspPesq = (pesq.tipoTransporte || 'stco').toLowerCase().trim();
            if (inpTransp) inpTransp.value = tipoTranspPesq;
            if (inpSentido) inpSentido.value = pesq.viagem ? String(pesq.viagem) : '';

            const veicsList = Array.isArray(pesq.veiculos) ? pesq.veiculos : [];
            const boxVeicStatus = document.getElementById('box-veiculo-status-pesquisador');
            if (boxVeicStatus) {
                if (veicsList.length > 0) {
                    const prefsTxt = veicsList.map(function(v) {
                        return escapeHtml(typeof formatarNumeroVeiculo === 'function' ? formatarNumeroVeiculo(v.prefixo) : String(v.prefixo || ''));
                    }).join(', ');
                    boxVeicStatus.style.background = '#eff6ff';
                    boxVeicStatus.style.borderColor = '#bfdbfe';
                    boxVeicStatus.style.color = '#1e3a8a';
                    boxVeicStatus.innerHTML = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;"><span>🚐</span><span><strong>Veículos registrados:</strong> ' + prefsTxt + '</span></div>';
                } else {
                    boxVeicStatus.style.background = '#f8fafc';
                    boxVeicStatus.style.borderColor = '#e2e8f0';
                    boxVeicStatus.style.color = '#64748b';
                    boxVeicStatus.innerHTML = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;"><span>🚐</span><span><strong>Veículo:</strong> Não informado pelo gerente</span></div>';
                }
                boxVeicStatus.style.display = 'block';
            }

            if (infoBox) {
                const transpLabel = tipoTranspPesq.toUpperCase();
                const viagemLabel = pesq.viagem ? escapeHtml(String(pesq.viagem)) : 'Livre';
                let veicHtml = '';
                if (veicsList.length > 0) {
                    const prefsTxt = veicsList.map(function(v) {
                        return escapeHtml(typeof formatarNumeroVeiculo === 'function' ? formatarNumeroVeiculo(v.prefixo) : String(v.prefixo || ''));
                    }).join(', ');
                    veicHtml = ' &nbsp;|&nbsp; 🚐 Veículos registrados: <strong>' + prefsTxt + '</strong>';
                } else {
                    veicHtml = ' &nbsp;|&nbsp; 🚐 Veículo: <strong style="color: #64748b;">Não informado</strong>';
                }
                infoBox.innerHTML = '👤 Gerente: <strong>' + escapeHtml(pesq.gerenteNome || 'Gerente') + '</strong> &nbsp;|&nbsp; 🚌 Transporte: <strong>' + escapeHtml(transpLabel) + '</strong> &nbsp;|&nbsp; 🧭 Viagem: <strong>' + viagemLabel + '</strong>' + veicHtml;
                infoBox.style.display = 'block';
            }

            if (typeof atualizarBotaoIniciar === 'function') {
                atualizarBotaoIniciar();
            }
        }

        function cbAlternarVisaoDashboard(modo) {
            const wrapNormal = document.getElementById('wrap-tabela-normal');
            const wrapPesq = document.getElementById('wrap-tabela-pesquisas');
            const btnNormal = document.getElementById('btn-visao-normal');
            const btnPesq = document.getElementById('btn-visao-pesquisas');
            const isPesquisas = (modo === 'pesquisas');

            if (wrapNormal) wrapNormal.style.display = isPesquisas ? 'none' : 'block';
            if (wrapPesq) wrapPesq.style.display = isPesquisas ? 'block' : 'none';

            if (btnNormal) {
                btnNormal.style.background = isPesquisas ? '#ffffff' : '#2563eb';
                btnNormal.style.color = isPesquisas ? '#475569' : '#ffffff';
                btnNormal.style.borderColor = isPesquisas ? '#cbd5e1' : '#2563eb';
            }
            if (btnPesq) {
                btnPesq.style.background = isPesquisas ? '#2563eb' : '#ffffff';
                btnPesq.style.color = isPesquisas ? '#ffffff' : '#475569';
                btnPesq.style.borderColor = isPesquisas ? '#2563eb' : '#cbd5e1';
            }
        }
    </script>

    <?php if ($isAdmin || $isGerente || $isVisualizador || $isSupervisor): ?>
    <!-- MODAL: REGISTROS E EXPORTAÇÃO DE RELATÓRIO DA PESQUISA -->
    <div class="modal-overlay" id="modalRegistrosPesquisa" style="z-index: 99999; padding: 16px;" onclick="if(event.target===this) fecharModalRegistrosPesquisa();">
        <div style="width: 100%; max-width: 1120px; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; padding: 0; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); background: #ffffff;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; gap: 12px; flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <button type="button" onclick="fecharModalRegistrosPesquisa()" style="background: #ffffff; color: #0f172a; border: 1px solid #cbd5e1; padding: 7px 12px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                        ← Voltar
                    </button>
                    <div>
                        <div id="modal-pesq-titulo" style="font-size: 1.05rem; font-weight: 800; color: #0f172a;">Registros da Pesquisa</div>
                        <div id="modal-pesq-subtitulo" style="font-size: 0.8rem; color: #64748b;">Carregando detalhes...</div>
                    </div>
                </div>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <div style="position: relative; display: inline-block;">
                        <button type="button" id="btn-export-pesq-modal" onclick="toggleExportPesquisaModalMenu(event)" style="background: #0f172a; color: #ffffff; border: none; padding: 8px 14px; border-radius: 10px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                            📥 Exportar Relatório de Pesquisa ▼
                        </button>
                        <div id="menu-export-pesq-modal" style="display: none; position: absolute; right: 0; top: 112%; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 10px; box-shadow: 0 10px 25px rgba(0,0,0,0.15); min-width: 220px; z-index: 1000; padding: 6px 0;">
                            <a href="javascript:void(0)" onclick="exportarRelatorioPesquisaModal('pdf')" style="display: flex; align-items: center; gap: 8px; padding: 10px 14px; font-size: 0.83rem; color: #be123c; font-weight: 700; text-decoration: none;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                📄 Exportar para PDF
                            </a>
                            <a href="javascript:void(0)" onclick="exportarRelatorioPesquisaModal('csv')" style="display: flex; align-items: center; gap: 8px; padding: 10px 14px; font-size: 0.83rem; color: #15803d; font-weight: 700; text-decoration: none;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                📊 Exportar para CSV
                            </a>
                            <a href="javascript:void(0)" onclick="exportarRelatorioPesquisaModal('doc')" style="display: flex; align-items: center; gap: 8px; padding: 10px 14px; font-size: 0.83rem; color: #1d4ed8; font-weight: 700; text-decoration: none;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                📝 Exportar para DOC
                            </a>
                        </div>
                    </div>
                    <button type="button" onclick="fecharModalRegistrosPesquisa()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; padding: 4px; line-height: 1;">&times;</button>
                </div>
            </div>

            <div id="modal-pesq-resumo-bar" style="padding: 10px 20px; background: #eff6ff; border-bottom: 1px solid #bfdbfe; display: flex; gap: 16px; flex-wrap: wrap; font-size: 0.82rem; font-weight: 700; color: #1e3a8a;"></div>

            <div style="padding: 14px 20px; overflow: auto; flex: 1;">
                <table class="apps-table" style="width: 100%; border-collapse: collapse; font-size: 0.83rem;">
                    <thead>
                        <tr style="border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 0.75rem; text-transform: uppercase;">
                            <th style="padding: 9px 7px; text-align: center;">ID</th>
                            <th style="padding: 9px 7px; text-align: center;">Data</th>
                            <th style="padding: 9px 7px; text-align: center;">Hora</th>
                            <th style="padding: 9px 7px; text-align: left;">Empresa</th>
                            <th style="padding: 9px 7px; text-align: left;">Local</th>
                            <th style="padding: 9px 7px; text-align: left;">Linha</th>
                            <th style="padding: 9px 7px; text-align: left;">Veículo</th>
                            <th style="padding: 9px 7px; text-align: center;">Viagem</th>
                            <th style="padding: 9px 7px; text-align: center;">Operação</th>
                            <th style="padding: 9px 7px; text-align: right;">Passageiros</th>
                            <th style="padding: 9px 7px; text-align: center;">Ocupação</th>
                            <th style="padding: 9px 7px; text-align: left;">Pesquisador</th>
                        </tr>
                    </thead>
                    <tbody id="modal-pesq-tbody">
                        <tr><td colspan="12" style="text-align: center; padding: 28px; color: #64748b;">Carregando registros...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        let cbModalPesqPayload = null;

        function fecharModalRegistrosPesquisa() {
            const modal = document.getElementById('modalRegistrosPesquisa');
            const menu = document.getElementById('menu-export-pesq-modal');
            if (menu) menu.style.display = 'none';
            if (modal) {
                modal.classList.remove('active');
                modal.style.display = 'none';
            }
        }

        function toggleExportPesquisaModalMenu(ev) {
            if (ev) ev.stopPropagation();
            const menu = document.getElementById('menu-export-pesq-modal');
            if (!menu) return;
            menu.style.display = (menu.style.display === 'block') ? 'none' : 'block';
        }

        document.addEventListener('click', function(ev) {
            const menu = document.getElementById('menu-export-pesq-modal');
            const btn = document.getElementById('btn-export-pesq-modal');
            if (menu && menu.style.display === 'block' && btn && !btn.contains(ev.target) && !menu.contains(ev.target)) {
                menu.style.display = 'none';
            }
        });

        function abrirModalRegistrosPesquisa(idPesquisa) {
            const modal = document.getElementById('modalRegistrosPesquisa');
            const tbody = document.getElementById('modal-pesq-tbody');
            const titulo = document.getElementById('modal-pesq-titulo');
            const subtitulo = document.getElementById('modal-pesq-subtitulo');
            const resumoBar = document.getElementById('modal-pesq-resumo-bar');
            if (!modal || !tbody) return;

            cbModalPesqPayload = null;
            if (titulo) titulo.textContent = 'Registros da Pesquisa #' + idPesquisa;
            if (subtitulo) subtitulo.textContent = 'Carregando registros...';
            if (resumoBar) resumoBar.innerHTML = '';
            tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;padding:28px;color:#64748b;">Carregando registros...</td></tr>';
            modal.classList.add('active');
            modal.style.setProperty('display', 'flex', 'important');

            fetch('index.php?ajax_pesquisa_registros=1&idPesquisa=' + encodeURIComponent(idPesquisa))
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.success) {
                        tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;padding:28px;color:#dc2626;">' + escapeHtml((data && data.message) || 'Erro ao carregar registros.') + '</td></tr>';
                        return;
                    }
                    cbModalPesqPayload = data;
                    const p = data.pesquisa || {};
                    const t = data.totais || {};
                    if (titulo) titulo.textContent = (p.nome || ('Pesquisa #' + idPesquisa));
                    if (subtitulo) {
                        subtitulo.textContent = 'Gerente: ' + (p.gerenteNome || 'Gerente') + ' | Transporte: ' + String(p.tipoTransporte || 'STCO').toUpperCase() + ' | Viagem: ' + (p.viagem || 'Livre');
                    }
                    if (resumoBar) {
                        resumoBar.innerHTML = '<span>🚍 Registros: ' + Number(t.registros || 0).toLocaleString('pt-BR') + '</span>' +
                            '<span>👥 Passageiros: ' + Number(t.passageiros || 0).toLocaleString('pt-BR') + '</span>' +
                            '<span>📌 Status: ' + (p.status === 'em_andamento' ? 'Em Andamento' : 'Concluída') + '</span>';
                    }
                    const regs = data.registros || [];
                    if (regs.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;padding:28px;color:#94a3b8;">Nenhum registro lançado nesta pesquisa até o momento.</td></tr>';
                        return;
                    }
                    tbody.innerHTML = regs.map(r => {
                        const linhaTxt = escapeHtml(r.linhaNumero || '') + (r.linhaDescricao ? '<span style="display:block;font-size:0.72rem;color:#64748b;font-weight:500;">' + escapeHtml(r.linhaDescricao) + '</span>' : '');
                        return '<tr style="border-bottom:1px solid #f1f5f9;">' +
                            '<td style="padding:8px 7px;text-align:center;color:#64748b;font-weight:700;">' + escapeHtml(r.id) + '</td>' +
                            '<td style="padding:8px 7px;text-align:center;">' + escapeHtml(r.data) + '</td>' +
                            '<td style="padding:8px 7px;text-align:center;color:#2563eb;font-weight:700;">' + escapeHtml(r.hora) + '</td>' +
                            '<td style="padding:8px 7px;">' + escapeHtml(r.empresa) + '</td>' +
                            '<td style="padding:8px 7px;">' + escapeHtml(r.local) + '</td>' +
                            '<td style="padding:8px 7px;font-weight:700;">' + linhaTxt + '</td>' +
                            '<td style="padding:8px 7px;">' + escapeHtml(r.veiculo) + '</td>' +
                            '<td style="padding:8px 7px;text-align:center;">' + escapeHtml(r.viagem) + '</td>' +
                            '<td style="padding:8px 7px;text-align:center;">' + escapeHtml(r.operacao) + '</td>' +
                            '<td style="padding:8px 7px;text-align:right;font-weight:800;color:#1d4ed8;">' + Number(r.passageiros || 0).toLocaleString('pt-BR') + '</td>' +
                            '<td style="padding:8px 7px;text-align:center;font-weight:800;">' + Number(r.ocupacao || 0) + '%</td>' +
                            '<td style="padding:8px 7px;">' + escapeHtml(r.pesquisador) + '</td>' +
                        '</tr>';
                    }).join('');
                })
                .catch(err => {
                    console.error(err);
                    tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;padding:28px;color:#dc2626;">Erro de conexão ao carregar registros.</td></tr>';
                });
        }

        function exportarRelatorioPesquisaModal(formato) {
            const menu = document.getElementById('menu-export-pesq-modal');
            if (menu) menu.style.display = 'none';
            if (!cbModalPesqPayload || !cbModalPesqPayload.success) {
                alert('Aguarde o carregamento dos registros da pesquisa.');
                return;
            }
            const p = cbModalPesqPayload.pesquisa || {};
            const t = cbModalPesqPayload.totais || {};
            const regs = cbModalPesqPayload.registros || [];
            const safeNome = String(p.nome || ('pesquisa_' + p.idPesquisa)).replace(/[^a-zA-Z0-9_-]+/g, '_');
            const headers = ['ID', 'Data', 'Hora', 'Empresa', 'Local', 'Linha', 'Veículo', 'Viagem', 'Operação', 'Passageiros', 'Ocupação', 'Pesquisador'];
            const rowsData = regs.map(r => [
                r.id, r.data, r.hora, r.empresa, r.local,
                r.linhaNumero + (r.linhaDescricao ? ' - ' + r.linhaDescricao : ''),
                r.veiculo, r.viagem, r.operacao,
                Number(r.passageiros || 0).toLocaleString('pt-BR'),
                Number(r.ocupacao || 0) + '%',
                r.pesquisador
            ]);

            if (formato === 'csv') {
                const toCsv = (arr) => arr.map(v => '"' + String(v == null ? '' : v).replace(/\n+/g, ' ').replace(/"/g, '""') + '"').join(';');
                const lines = [toCsv(headers), ...rowsData.map(toCsv)];
                const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'Relatorio_' + safeNome + '.csv';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                return;
            }

            if (formato === 'doc') {
                const ths = headers.map(h => '<th style="background:#1e3a8a;color:#ffffff;padding:6px 8px;border:1px solid #cbd5e1;font-size:11px;">' + escapeHtml(h) + '</th>').join('');
                const trs = rowsData.length
                    ? rowsData.map(row => '<tr>' + row.map(c => '<td style="padding:5px 7px;border:1px solid #cbd5e1;font-size:11px;">' + escapeHtml(String(c ?? '')) + '</td>').join('') + '</tr>').join('')
                    : '<tr><td colspan="12" style="padding:14px;text-align:center;border:1px solid #cbd5e1;">Nenhum registro lançado</td></tr>';
                const htmlDoc = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + escapeHtml(p.nome || 'Relatório') + '</title></head><body style="font-family:Arial,sans-serif;">' +
                    '<h2 style="margin:0 0 4px;">contaBuzu — Relatório de Pesquisa: ' + escapeHtml(p.nome || ('#' + p.idPesquisa)) + '</h2>' +
                    '<p style="margin:0 0 12px;color:#475569;font-size:12px;">Gerente: ' + escapeHtml(p.gerenteNome || 'Gerente') + ' | Transporte: ' + escapeHtml(String(p.tipoTransporte || 'STCO').toUpperCase()) + ' | Registros: ' + (t.registros || 0) + ' | Passageiros: ' + (t.passageiros || 0) + '</p>' +
                    '<table style="width:100%;border-collapse:collapse;"><thead><tr>' + ths + '</tr></thead><tbody>' + trs + '</tbody></table></body></html>';
                const blob = new Blob(['\uFEFF' + htmlDoc], { type: 'application/msword;charset=utf-8;' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'Relatorio_' + safeNome + '.doc';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                return;
            }

            if (!window.jspdf || !window.jspdf.jsPDF) {
                alert('Biblioteca jsPDF não disponível no momento.');
                return;
            }
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF({ orientation: 'landscape', unit: 'pt', format: 'a4' });
            const pageW = doc.internal.pageSize.getWidth();
            doc.setFillColor(15, 23, 42);
            doc.rect(0, 0, pageW, 54, 'F');
            doc.setFont('helvetica', 'bold'); doc.setFontSize(14); doc.setTextColor(255, 255, 255);
            doc.text('contaBuzu — Relatório de Pesquisa: ' + (p.nome || ('#' + p.idPesquisa)), 30, 24);
            doc.setFont('helvetica', 'normal'); doc.setFontSize(9); doc.setTextColor(203, 213, 225);
            doc.text('Gerente: ' + (p.gerenteNome || 'Gerente') + ' | Transporte: ' + String(p.tipoTransporte || 'STCO').toUpperCase() + ' | Registros: ' + (t.registros || 0) + ' | Passageiros: ' + (t.passageiros || 0), 30, 42);
            doc.setFontSize(8.5);
            doc.text('Emitido em: ' + new Date().toLocaleString('pt-BR'), pageW - 30, 24, { align: 'right' });

            const body = rowsData.length ? rowsData : [['—', '—', '—', 'Nenhum registro lançado', '', '', '', '', '', '0', '0%', '—']];
            if (typeof doc.autoTable === 'function') {
                doc.autoTable({
                    startY: 66,
                    head: [headers],
                    body: body,
                    theme: 'grid',
                    styles: { fontSize: 7.5, cellPadding: 4 },
                    headStyles: { fillColor: [30, 58, 138], textColor: [255, 255, 255], fontStyle: 'bold' },
                    margin: { left: 25, right: 25 }
                });
            }
            doc.save('Relatorio_' + safeNome + '.pdf');
        }
    </script>
    <?php endif; ?>

    <!-- MODAL: OBSERVAÇÃO GERAL DO PESQUISADOR (ÔNIBUS NÃO LANÇADO NO HORÁRIO) -->
    <?php if (!$isVisualizador && !$isSupervisor): ?>
    <div class="modal-overlay" id="modalObservacaoGeral" style="z-index: 99999; padding: 16px;" onclick="if(event.target===this) fecharModalObservacaoGeral();">
        <div style="width: 100%; max-width: 540px; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); background: #ffffff;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #fefce8;">
                <div>
                    <div style="font-size: 1.05rem; font-weight: 800; color: #854d0e;">📝 Observação Geral (Registro Não Lançado)</div>
                    <div style="font-size: 0.78rem; color: #a16207;">Informe os dados do ônibus que passou para que o superior crie o registro</div>
                </div>
                <button type="button" onclick="fecharModalObservacaoGeral()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>
            <div style="padding: 18px 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 12px;">
                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Pesquisa *</label>
                    <select id="og_idPesquisa" onchange="aoMudarPesquisaObsGeral()" style="width: 100%; padding: 9px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                        <option value="">-- Selecione a pesquisa --</option>
                        <?php foreach ($pesquisasFiltroDisponiveis as $pdOg): ?>
                            <option value="<?php echo (int)$pdOg['idPesquisa']; ?>" <?php echo ($sessaoAtiva && (int)($sessaoAtiva['idPesquisa'] ?? 0) === (int)$pdOg['idPesquisa']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($pdOg['nome'] ?? ('Pesquisa #' . $pdOg['idPesquisa'])); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Linha</label>
                        <select id="og_idLinha" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="">-- Selecione --</option>
                            <?php foreach ($linhasDisponiveis as $lOg): ?>
                                <option value="<?php echo (int)$lOg['idLinha']; ?>" <?php echo ($sessaoAtiva && (int)($sessaoAtiva['idLinha'] ?? 0) === (int)$lOg['idLinha']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(($lOg['numero'] ?? '') . (!empty($lOg['descricao']) ? ' - ' . $lOg['descricao'] : '')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Local</label>
                        <select id="og_idLocal" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="">-- Selecione --</option>
                            <?php foreach ($locaisDisponiveis as $locOg): ?>
                                <option value="<?php echo (int)$locOg['idLocal']; ?>" <?php echo ($sessaoAtiva && (int)($sessaoAtiva['idLocal'] ?? 0) === (int)$locOg['idLocal']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($locOg['local']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Horário em que passou *</label>
                        <input type="time" id="og_horaPassagem" value="<?php echo date('H:i'); ?>" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 700; box-sizing: border-box;">
                    </div>
                    <div>
                        <label id="og_lbl_quantidade" style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Quantidade / Ocupação *</label>
                        <div id="og-wrap-percentual" style="display: none; flex-wrap: wrap; gap: 4px; margin-bottom: 4px;">
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(0, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">0%</button>
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(13, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">15%</button>
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(30, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">35%</button>
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(42, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">50%</button>
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(54, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">65%</button>
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(82, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">100%</button>
                            <button type="button" class="og-pct-btn" onclick="cbSelecionarPctObsGeral(100, this)" style="padding:5px 8px;border:1.5px solid #cbd5e1;border-radius:6px;background:#f8fafc;font-weight:700;font-size:0.74rem;cursor:pointer;">120%</button>
                        </div>
                        <input type="number" id="og_quantidade" min="0" value="0" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 700; box-sizing: border-box;">
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Ônibus / Veículo</label>
                        <select id="og_idVeiculo" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="0">Sem veículo / Não informado</option>
                            <?php foreach ($veiculosDisponiveis as $vOg): ?>
                                <option value="<?php echo (int)$vOg['idVeiculo']; ?>" data-prefixo="<?php echo htmlspecialchars(formatarNumeroVeiculo($vOg['prefixo'])); ?>">
                                    🚌 <?php echo htmlspecialchars(formatarNumeroVeiculo($vOg['prefixo'])); ?><?php echo !empty($vOg['placa']) ? ' - ' . htmlspecialchars($vOg['placa']) : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Operação</label>
                        <select id="og_tipoOperacao" onchange="cbAtualizarModoQtdObsGeral()" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="embarque">Embarque</option>
                            <option value="desembarque">Desembarque</option>
                            <option value="ocupacao">Ocupação</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Motivo / Observação</label>
                    <textarea id="og_justificativa" rows="2" placeholder="Ex: Ônibus passou rápido e não consegui registrar no horário..." style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-family: inherit; box-sizing: border-box;"></textarea>
                </div>
            </div>
            <div style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc;">
                <button type="button" onclick="fecharModalObservacaoGeral()" style="padding: 9px 16px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; border-radius: 8px; font-weight: 600; cursor: pointer;">Cancelar</button>
                <button type="button" onclick="salvarObservacaoGeral()" style="padding: 9px 18px; border: none; background: #ca8a04; color: #ffffff; border-radius: 8px; font-weight: 700; cursor: pointer;">Enviar Observação Geral</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- MODAIS PARA SUPERIORES (ADMIN, GERENTE, SUPERVISOR) -->
    <?php if ($isAdmin || $isGerente || $isSupervisor): ?>
    <!-- MODAL: APROVAR / REJEITAR OBSERVAÇÕES GERAIS PENDENTES DA PESQUISA -->
    <div class="modal-overlay" id="modalObsGeraisPesquisa" style="z-index: 99999; padding: 16px;" onclick="if(event.target===this) fecharModalObsGeraisPesquisa();">
        <div style="width: 100%; max-width: 780px; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); background: #ffffff;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #fff1f2;">
                <div>
                    <div id="modal-og-pesq-titulo" style="font-size: 1.05rem; font-weight: 800; color: #9f1239;">🔔 Observações Gerais Pendentes</div>
                    <div style="font-size: 0.78rem; color: #be123c;">Solicitações já formatadas pelo pesquisador — aceite para criar o registro automaticamente</div>
                </div>
                <button type="button" onclick="fecharModalObsGeraisPesquisa()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>
            <div id="modal-og-pesq-lista" style="padding: 16px 20px; overflow-y: auto; flex: 1; display: flex; flex-direction: column; gap: 12px;">
                <div style="text-align: center; color: #64748b; padding: 24px;">Carregando...</div>
            </div>
        </div>
    </div>

    <!-- MODAL: CRIAR REGISTRO MANUALMENTE (ADMIN / GERENTE / SUPERVISOR) -->
    <div class="modal-overlay" id="modalCriarRegistroSuperior" style="z-index: 99999; padding: 16px;" onclick="if(event.target===this) fecharModalCriarRegistroSuperior();">
        <div style="width: 100%; max-width: 600px; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); background: #ffffff;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #ecfdf5;">
                <div>
                    <div style="font-size: 1.05rem; font-weight: 800; color: #065f46;">➕ Criar Novo Registro na Pesquisa</div>
                    <div style="font-size: 0.78rem; color: #047857;">Crie um registro manualmente e atrele a um pesquisador da pesquisa</div>
                </div>
                <button type="button" onclick="fecharModalCriarRegistroSuperior()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>
            <div style="padding: 18px 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 12px;">
                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Pesquisa *</label>
                    <select id="cr_sup_idPesquisa" onchange="aoMudarPesquisaCriarRegSuperior()" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 700;">
                        <option value="">-- Selecione a pesquisa --</option>
                        <?php foreach ($pesquisasMetaSuperiores as $pm): ?>
                            <option value="<?php echo (int)$pm['idPesquisa']; ?>"><?php echo htmlspecialchars($pm['nome']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Atrelar ao Pesquisador *</label>
                    <select id="cr_sup_idUsuario" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                        <option value="">-- Selecione o pesquisador --</option>
                        <?php foreach ($usuariosPesquisadores as $upSup): ?>
                            <?php if (strcasecmp((string)($upSup['cargo'] ?? ''), 'pesquisador') === 0): ?>
                                <option value="<?php echo (int)$upSup['idusuarios']; ?>"><?php echo htmlspecialchars($upSup['nome'] ?? $upSup['login']); ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Linha</label>
                        <select id="cr_sup_idLinha" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="">-- Selecione --</option>
                            <?php foreach ($linhasDisponiveis as $lSup): ?>
                                <option value="<?php echo (int)$lSup['idLinha']; ?>"><?php echo htmlspecialchars(($lSup['numero'] ?? '') . (!empty($lSup['descricao']) ? ' - ' . $lSup['descricao'] : '')); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Local</label>
                        <select id="cr_sup_idLocal" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="">-- Selecione --</option>
                            <?php foreach ($locaisDisponiveis as $locSup): ?>
                                <option value="<?php echo (int)$locSup['idLocal']; ?>"><?php echo htmlspecialchars($locSup['local']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Data</label>
                        <input type="date" id="cr_sup_data" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Horário</label>
                        <input type="time" id="cr_sup_hora" value="<?php echo date('H:i'); ?>" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600; box-sizing: border-box;">
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Veículo</label>
                        <select id="cr_sup_idVeiculo" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="0">Sem veículo / Não informado</option>
                            <?php foreach ($veiculosDisponiveis as $vSup): ?>
                                <option value="<?php echo (int)$vSup['idVeiculo']; ?>">🚌 <?php echo htmlspecialchars(formatarNumeroVeiculo($vSup['prefixo'])); ?><?php echo !empty($vSup['placa']) ? ' - ' . htmlspecialchars($vSup['placa']) : ''; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Quantidade / Passageiros</label>
                        <input type="number" id="cr_sup_quantidade" min="0" value="0" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 700; box-sizing: border-box;">
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Operação</label>
                        <select id="cr_sup_tipoOperacao" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="embarque">Embarque</option>
                            <option value="desembarque">Desembarque</option>
                            <option value="ocupacao">Ocupação</option>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Viagem</label>
                        <select id="cr_sup_viagem" style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="">Livre / Não informado</option>
                            <option value="Ida">Ida</option>
                            <option value="Volta">Volta</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label style="display: block; font-weight: 700; font-size: 0.84rem; color: #1e293b; margin-bottom: 4px;">Observação (opcional)</label>
                    <input type="text" id="cr_sup_observacao" placeholder="Motivo ou observação..." style="width: 100%; padding: 9px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; box-sizing: border-box;">
                </div>
            </div>
            <div style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc;">
                <button type="button" onclick="fecharModalCriarRegistroSuperior()" style="padding: 9px 16px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; border-radius: 8px; font-weight: 600; cursor: pointer;">Cancelar</button>
                <button type="button" onclick="salvarCriarRegistroSuperior()" style="padding: 9px 18px; border: none; background: #059669; color: #ffffff; border-radius: 8px; font-weight: 700; cursor: pointer;">Criar Registro</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script>
        const cbPesquisasMetaSup = <?php echo json_encode($pesquisasMetaSuperiores ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        function cbSelecionarPctObsGeral(qtd, btnEl) {
            const inp = document.getElementById('og_quantidade');
            if (inp) inp.value = qtd;
            document.querySelectorAll('#og-wrap-percentual .og-pct-btn').forEach(b => {
                b.style.background = '#f8fafc'; b.style.borderColor = '#cbd5e1'; b.style.color = '#0f172a';
            });
            if (btnEl) {
                btnEl.style.background = '#faf5ff'; btnEl.style.borderColor = '#7e22ce'; btnEl.style.color = '#6b21a8';
            }
        }
        function cbAtualizarModoQtdObsGeral() {
            const pId = document.getElementById('og_idPesquisa') ? document.getElementById('og_idPesquisa').value : '';
            const p = (typeof cbPesquisasMap !== 'undefined' && cbPesquisasMap && pId) ? cbPesquisasMap[pId] : null;
            const opVal = (document.getElementById('og_tipoOperacao')?.value || '').toLowerCase();
            const inpContPainel = document.getElementById('input_tipoContagem')?.value || '';
            const tcBase = (window.cbActiveSessionTipoContagem || inpContPainel || '').toLowerCase();
            const isPerc = (p && String(p.modoContagem || '').toLowerCase() === 'percentual') || (tcBase.indexOf('perc') !== -1) || (opVal === 'desembarque');
            const wrapPct = document.getElementById('og-wrap-percentual');
            const inpQtd  = document.getElementById('og_quantidade');
            const lblQtd  = document.getElementById('og_lbl_quantidade');
            if (wrapPct) wrapPct.style.display = isPerc ? 'flex' : 'none';
            if (inpQtd)  inpQtd.style.display = isPerc ? 'none' : 'block';
            if (lblQtd)  lblQtd.textContent = isPerc ? 'Ocupação (%) *' : 'Quantidade (Passageiros) *';
        }
        function abrirModalObservacaoGeral() {
            const modal = document.getElementById('modalObservacaoGeral');
            if (!modal) return;
            const selPesqIni = document.getElementById('select_idPesquisa');
            const ogPesq = document.getElementById('og_idPesquisa');
            if (selPesqIni && selPesqIni.value && ogPesq && !ogPesq.value) {
                ogPesq.value = selPesqIni.value;
            }
            aoMudarPesquisaObsGeral();
            modal.classList.add('active');
            modal.style.setProperty('display', 'flex', 'important');
        }
        function fecharModalObservacaoGeral() {
            const modal = document.getElementById('modalObservacaoGeral');
            if (modal) { modal.classList.remove('active'); modal.style.display = 'none'; }
        }
        function aoMudarPesquisaObsGeral() {
            const pId = document.getElementById('og_idPesquisa') ? document.getElementById('og_idPesquisa').value : '';
            const p = (typeof cbPesquisasMap !== 'undefined' && cbPesquisasMap && pId) ? cbPesquisasMap[pId] : null;
            const selL = document.getElementById('og_idLinha');
            const selLoc = document.getElementById('og_idLocal');
            const selV = document.getElementById('og_idVeiculo');
            if (selL) {
                const linhas = (p && Array.isArray(p.linhas)) ? p.linhas : [];
                selL.innerHTML = '<option value="">-- Selecione --</option>' + linhas.map(l => '<option value="' + l.idLinha + '">' + escapeHtml(l.numero + (l.descricao ? ' - ' + l.descricao : '')) + '</option>').join('');
                if (window.cbActiveSessionIdLinha && selL.querySelector('option[value="' + window.cbActiveSessionIdLinha + '"]')) {
                    selL.value = String(window.cbActiveSessionIdLinha);
                }
            }
            if (selLoc) {
                const locais = (p && Array.isArray(p.locais)) ? p.locais : [];
                selLoc.innerHTML = '<option value="">-- Selecione --</option>' + locais.map(loc => '<option value="' + loc.idLocal + '">' + escapeHtml(loc.local) + '</option>').join('');
                if (window.cbActiveSessionIdLocal && selLoc.querySelector('option[value="' + window.cbActiveSessionIdLocal + '"]')) {
                    selLoc.value = String(window.cbActiveSessionIdLocal);
                }
            }
            if (selV) {
                const tp = (p && p.tipoTransporte) ? String(p.tipoTransporte).toLowerCase().trim() : '';
                const veicsIds = (p && Array.isArray(p.veiculos) && p.veiculos.length > 0) ? new Set(p.veiculos.map(v => String(v.idVeiculo))) : null;
                Array.from(selV.options).forEach(opt => {
                    if (!opt.value || opt.value === '0') { opt.hidden = false; opt.disabled = false; opt.style.display = ''; return; }
                    let ok = true;
                    if (veicsIds) ok = veicsIds.has(String(opt.value));
                    else if (tp === 'stco' || tp === 'brt') {
                        const dig = String(opt.getAttribute('data-prefixo') || opt.textContent || '').replace(/\D/g, '');
                        ok = (tp === 'stco') ? (dig.length > 0 && (dig[0] === '2' || dig[0] === '3')) : (dig.length > 0 && dig[0] === '4');
                    }
                    opt.hidden = !ok; opt.disabled = !ok; opt.style.display = ok ? '' : 'none';
                });
                if (selV.selectedOptions[0] && selV.selectedOptions[0].disabled) selV.value = '0';
            }
            cbAtualizarModoQtdObsGeral();
        }
        function salvarObservacaoGeral() {
            const idPesq = document.getElementById('og_idPesquisa')?.value || '';
            const hora   = document.getElementById('og_horaPassagem')?.value || '';
            const qtd    = document.getElementById('og_quantidade')?.value || '0';
            if (!idPesq || !hora) { alert('Selecione a pesquisa e o horário em que o ônibus passou.'); return; }
            const fd = new FormData();
            fd.append('action', 'criar_observacao_geral');
            fd.append('idPesquisa', idPesq);
            if (typeof activeContagemId !== 'undefined' && activeContagemId) fd.append('idPesquisaPesquisador', activeContagemId);
            fd.append('idLinha', document.getElementById('og_idLinha')?.value || '');
            fd.append('idLocal', document.getElementById('og_idLocal')?.value || '');
            fd.append('idVeiculo', document.getElementById('og_idVeiculo')?.value || '0');
            fd.append('horaPassagem', hora);
            fd.append('quantidade', qtd);
            fd.append('tipoOperacao', document.getElementById('og_tipoOperacao')?.value || 'embarque');
            fd.append('justificativa', document.getElementById('og_justificativa')?.value || '');
            fd.append('ajax', '1');
            fetch('index.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data && data.success) {
                        alert(data.message || 'Observação geral enviada!');
                        fecharModalObservacaoGeral();
                    } else {
                        alert((data && data.message) || 'Erro ao enviar observação geral.');
                    }
                });
        }

        function decidirObsRegistroDash(decisao) {
            if (!editDashDadosAtuais || !editDashDadosAtuais.idContagem) return;
            const fd = new FormData();
            fd.append('action', 'decidir_observacao_registro');
            fd.append('idContagem', editDashDadosAtuais.idContagem);
            fd.append('decisao', decisao);
            fd.append('ajax', '1');
            fetch('index.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data && data.success) {
                        fecharModalEdicaoDashboard();
                        alert(data.message || 'Decisão registrada!');
                        window.location.reload();
                    } else {
                        alert((data && data.message) || 'Erro ao processar decisão.');
                    }
                });
        }

        function abrirModalObsGeraisPesquisa(idPesquisa) {
            const modal = document.getElementById('modalObsGeraisPesquisa');
            const lista = document.getElementById('modal-og-pesq-lista');
            const tit   = document.getElementById('modal-og-pesq-titulo');
            if (!modal || !lista) return;
            lista.innerHTML = '<div style="text-align:center;color:#64748b;padding:24px;">Carregando observações gerais...</div>';
            modal.classList.add('active');
            modal.style.setProperty('display', 'flex', 'important');
            fetch('index.php?ajax_obs_gerais_pesquisa=1&idPesquisa=' + encodeURIComponent(idPesquisa))
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.success) {
                        lista.innerHTML = '<div style="text-align:center;color:#dc2626;padding:24px;">' + escapeHtml((data && data.message) || 'Erro ao carregar.') + '</div>';
                        return;
                    }
                    if (tit) tit.textContent = '🔔 Observações Gerais — ' + (data.pesquisaNome || ('Pesquisa #' + idPesquisa));
                    const obsList = data.observacoes || [];
                    if (obsList.length === 0) {
                        lista.innerHTML = '<div style="text-align:center;color:#94a3b8;padding:24px;">Nenhuma observação geral pendente para esta pesquisa.</div>';
                        return;
                    }
                    lista.innerHTML = obsList.map(o => {
                        return '<div id="card-og-' + o.idObsGeral + '" style="border:1.5px solid #fecdd3;border-radius:12px;padding:14px;background:#fffafa;display:flex;flex-direction:column;gap:8px;">' +
                            '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;">' +
                                '<strong style="color:#0f172a;">👤 ' + escapeHtml(o.pesquisadorNome) + '</strong>' +
                                '<span style="font-size:0.78rem;font-weight:700;color:#2563eb;background:#eff6ff;padding:2px 8px;border-radius:6px;">⏰ Horário: ' + escapeHtml(o.horaPassagem) + '</span>' +
                            '</div>' +
                            '<div style="font-size:0.84rem;color:#334155;display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:6px;">' +
                                '<div><strong>Linha:</strong> ' + escapeHtml(o.linhaNumero + (o.linhaDescricao ? ' - ' + o.linhaDescricao : '')) + '</div>' +
                                '<div><strong>Local:</strong> ' + escapeHtml(o.localNome) + '</div>' +
                                '<div><strong>Veículo:</strong> ' + escapeHtml(o.veiculoPrefixo) + '</div>' +
                                '<div><strong>Quantidade:</strong> ' + Number(o.quantidade || 0).toLocaleString('pt-BR') + ' (' + escapeHtml(o.tipoOperacao || 'embarque') + ')</div>' +
                            '</div>' +
                            (o.justificativa ? '<div style="font-size:0.82rem;color:#64748b;background:#ffffff;padding:6px 10px;border-radius:6px;border:1px solid #e2e8f0;">💬 ' + escapeHtml(o.justificativa) + '</div>' : '') +
                            '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:4px;">' +
                                '<button type="button" onclick="decidirObsGeral(' + o.idObsGeral + ', \'rejeitar\')" style="background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;padding:6px 12px;border-radius:8px;font-weight:700;font-size:0.8rem;cursor:pointer;">❌ Rejeitar</button>' +
                                '<button type="button" onclick="decidirObsGeral(' + o.idObsGeral + ', \'aceitar\')" style="background:#16a34a;color:#ffffff;border:none;padding:6px 14px;border-radius:8px;font-weight:700;font-size:0.8rem;cursor:pointer;">✅ Aceitar e Criar Registro</button>' +
                            '</div>' +
                        '</div>';
                    }).join('');
                });
        }
        function fecharModalObsGeraisPesquisa() {
            const modal = document.getElementById('modalObsGeraisPesquisa');
            if (modal) { modal.classList.remove('active'); modal.style.display = 'none'; }
        }
        function decidirObsGeral(idObsGeral, decisao) {
            const fd = new FormData();
            fd.append('action', 'decidir_observacao_geral');
            fd.append('idObsGeral', idObsGeral);
            fd.append('decisao', decisao);
            fd.append('ajax', '1');
            fetch('index.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data && data.success) {
                        alert(data.message || 'Operação concluída!');
                        window.location.reload();
                    } else {
                        alert((data && data.message) || 'Erro ao processar observação geral.');
                    }
                });
        }

        function abrirModalCriarRegistroSuperior() {
            const modal = document.getElementById('modalCriarRegistroSuperior');
            if (!modal) return;
            modal.classList.add('active');
            modal.style.setProperty('display', 'flex', 'important');
        }
        function fecharModalCriarRegistroSuperior() {
            const modal = document.getElementById('modalCriarRegistroSuperior');
            if (modal) { modal.classList.remove('active'); modal.style.display = 'none'; }
        }
        function aoMudarPesquisaCriarRegSuperior() {
            const pId = document.getElementById('cr_sup_idPesquisa')?.value || '';
            const meta = (cbPesquisasMetaSup && pId) ? cbPesquisasMetaSup[pId] : null;
            if (!meta) return;
            const selL = document.getElementById('cr_sup_idLinha');
            const selLoc = document.getElementById('cr_sup_idLocal');
            const selUsu = document.getElementById('cr_sup_idUsuario');
            if (selL && meta.linhas && meta.linhas.length) {
                selL.innerHTML = '<option value="">-- Selecione --</option>' + meta.linhas.map(l => '<option value="' + l.idLinha + '">' + escapeHtml(l.numero + (l.descricao ? ' - ' + l.descricao : '')) + '</option>').join('');
            }
            if (selLoc && meta.locais && meta.locais.length) {
                selLoc.innerHTML = '<option value="">-- Selecione --</option>' + meta.locais.map(loc => '<option value="' + loc.idLocal + '">' + escapeHtml(loc.local) + '</option>').join('');
            }
            if (selUsu && meta.usuarios && meta.usuarios.length) {
                selUsu.innerHTML = '<option value="">-- Selecione o pesquisador --</option>' + meta.usuarios.map(u => '<option value="' + u.idusuarios + '">' + escapeHtml(u.nome) + '</option>').join('');
            }
        }
        function salvarCriarRegistroSuperior() {
            const idPesq = document.getElementById('cr_sup_idPesquisa')?.value || '';
            const idUsu  = document.getElementById('cr_sup_idUsuario')?.value || '';
            if (!idPesq || !idUsu) { alert('Selecione a pesquisa e o pesquisador.'); return; }
            const fd = new FormData();
            fd.append('action', 'criar_registro_superior');
            fd.append('idPesquisa', idPesq);
            fd.append('idUsuario', idUsu);
            fd.append('idLinha', document.getElementById('cr_sup_idLinha')?.value || '');
            fd.append('idLocal', document.getElementById('cr_sup_idLocal')?.value || '');
            fd.append('data', document.getElementById('cr_sup_data')?.value || '');
            fd.append('hora', document.getElementById('cr_sup_hora')?.value || '');
            fd.append('idVeiculo', document.getElementById('cr_sup_idVeiculo')?.value || '0');
            fd.append('quantidade', document.getElementById('cr_sup_quantidade')?.value || '0');
            fd.append('tipoOperacao', document.getElementById('cr_sup_tipoOperacao')?.value || 'embarque');
            fd.append('viagem', document.getElementById('cr_sup_viagem')?.value || '');
            fd.append('observacao', document.getElementById('cr_sup_observacao')?.value || '');
            fd.append('ajax', '1');
            fetch('index.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data && data.success) {
                        alert(data.message || 'Registro criado com sucesso!');
                        window.location.reload();
                    } else {
                        alert((data && data.message) || 'Erro ao criar registro.');
                    }
                });
        }
    </script>

    <?php if ($isAdmin || $isGerente || $isSupervisor): ?>
    <!-- MODAL: EDITAR PESQUISA E VÍNCULOS (PERMITIDO PARA GERENTE/COORDENADOR, SUPERVISOR E ADMIN MESMO APÓS FINALIZADA) -->
    <div class="modal-overlay" id="modalEditarVinculosPesquisa" style="z-index: 99999; padding: 16px;" onclick="if(event.target===this) fecharModalEditarVinculosPesquisa();">
        <div style="width: 100%; max-width: 720px; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; border-radius: 16px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); background: #ffffff;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f0fdf4;">
                <div>
                    <div id="modal-ev-titulo" style="font-size: 1.05rem; font-weight: 800; color: #166534;">✏️ Editar Pesquisa</div>
                    <div style="font-size: 0.78rem; color: #15803d;">Altere os dados, observação geral, linhas, locais e vínculos da pesquisa</div>
                </div>
                <button type="button" onclick="fecharModalEditarVinculosPesquisa()" style="background: none; border: none; font-size: 1.6rem; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>
            <div style="padding: 18px 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 14px;">
                <input type="hidden" id="ev_idPesquisa" value="">
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px;">
                    <div>
                        <label style="font-weight: 800; font-size: 0.82rem; color: #1e293b; display: block; margin-bottom: 4px;">Nome da Pesquisa</label>
                        <input type="text" id="ev_nome" style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; font-size: 0.85rem; color: #1e293b;">
                    </div>
                    <div>
                        <label style="font-weight: 800; font-size: 0.82rem; color: #1e293b; display: block; margin-bottom: 4px;">Transporte</label>
                        <select id="ev_tipoTransporte" style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; font-size: 0.85rem; color: #1e293b; background: #ffffff;">
                            <option value="stco">STCO (Ônibus)</option>
                            <option value="ste">STE (Complementar)</option>
                            <option value="metropolitano">Metropolitano</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-weight: 800; font-size: 0.82rem; color: #1e293b; display: block; margin-bottom: 4px;">Sentido / Viagem</label>
                        <select id="ev_viagem" style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; font-size: 0.85rem; color: #1e293b; background: #ffffff;">
                            <option value="">Livre (Ida e Volta)</option>
                            <option value="Ida">Ida</option>
                            <option value="Volta">Volta</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-weight: 800; font-size: 0.82rem; color: #1e293b; display: block; margin-bottom: 4px;">Tipo de Contagem</label>
                        <select id="ev_modoContagem" style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; font-size: 0.85rem; color: #1e293b; background: #ffffff;">
                            <option value="livre">Contagem Livre</option>
                            <option value="percentual">Definida (Pré-configurada)</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label style="font-weight: 800; font-size: 0.85rem; color: #1e293b; display: block; margin-bottom: 4px;">Observação Geral da Pesquisa</label>
                    <textarea id="ev_observacaoGeral" rows="2" placeholder="Observações gerais da pesquisa..." style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 8px 10px; font-size: 0.84rem; color: #1e293b; resize: vertical;"></textarea>
                </div>
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label style="font-weight: 800; font-size: 0.85rem; color: #1e293b;">Pesquisadores Vinculados</label>
                        <input type="text" placeholder="🔍 Buscar..." onkeyup="cbFiltrarOpcoesGerente('ev-box-pesquisadores', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 140px;">
                    </div>
                    <div id="ev-box-pesquisadores" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 130px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                        <?php foreach ($usuariosPesquisadoresCriacao as $uEv): ?>
                            <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer;">
                                <input type="checkbox" class="ev-chk-pesq" value="<?php echo (int)$uEv['idusuarios']; ?>" style="accent-color: #0054A6;">
                                <span style="font-weight: 600;"><?php echo htmlspecialchars($uEv['nome'] ?? $uEv['login']); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label style="font-weight: 800; font-size: 0.85rem; color: #1e293b;">Supervisores Vinculados</label>
                        <input type="text" placeholder="🔍 Buscar..." onkeyup="cbFiltrarOpcoesGerente('ev-box-supervisores', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 140px;">
                    </div>
                    <div id="ev-box-supervisores" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 120px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                        <?php if (empty($usuariosSupervisoresCriacao)): ?>
                            <span style="font-size: 0.8rem; color: #94a3b8; grid-column: 1 / -1;">Nenhum supervisor cadastrado.</span>
                        <?php else: ?>
                            <?php foreach ($usuariosSupervisoresCriacao as $sEv): ?>
                                <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer;">
                                    <input type="checkbox" class="ev-chk-sup" value="<?php echo (int)$sEv['idusuarios']; ?>" style="accent-color: #b45309;">
                                    <span style="font-weight: 600;"><?php echo htmlspecialchars($sEv['nome'] ?? $sEv['login']); ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label style="font-weight: 800; font-size: 0.85rem; color: #1e293b;">Visualizadores Vinculados</label>
                        <input type="text" placeholder="🔍 Buscar..." onkeyup="cbFiltrarOpcoesGerente('ev-box-visualizadores', this.value)" style="border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px 8px; font-size: 0.78rem; width: 140px;">
                    </div>
                    <div id="ev-box-visualizadores" style="border: 1.5px solid #cbd5e1; border-radius: 8px; max-height: 120px; overflow-y: auto; padding: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 6px; background: #f8fafc;">
                        <?php if (empty($usuariosVisualizadoresCriacao)): ?>
                            <span style="font-size: 0.8rem; color: #94a3b8; grid-column: 1 / -1;">Nenhum visualizador cadastrado.</span>
                        <?php else: ?>
                            <?php foreach ($usuariosVisualizadoresCriacao as $vEv): ?>
                                <label class="cb-gerente-chk-item" style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; color: #1e293b; background: #ffffff; padding: 5px 8px; border-radius: 6px; border: 1px solid #e2e8f0; cursor: pointer;">
                                    <input type="checkbox" class="ev-chk-vis" value="<?php echo (int)$vEv['idusuarios']; ?>" style="accent-color: #0e7490;">
                                    <span style="font-weight: 600;"><?php echo htmlspecialchars($vEv['nome'] ?? $vEv['login']); ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc;">
                <button type="button" onclick="fecharModalEditarVinculosPesquisa()" style="padding: 9px 16px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; border-radius: 8px; font-weight: 600; cursor: pointer;">Cancelar</button>
                <button type="button" id="btnSalvarVinculosPesq" onclick="salvarVinculosPesquisa()" style="padding: 9px 18px; border: none; background: #15803d; color: #ffffff; border-radius: 8px; font-weight: 700; cursor: pointer;">Salvar Vínculos</button>
            </div>
        </div>
    </div>

    <script>
        function abrirModalEditarVinculosPesquisa(idPesquisa) {
            const modal = document.getElementById('modalEditarVinculosPesquisa');
            if (!modal) return;
            document.getElementById('ev_idPesquisa').value = idPesquisa;
            document.getElementById('modal-ev-titulo').textContent = '👥 Editar Vínculos — Pesquisa #' + idPesquisa;
            const avisoEl = document.getElementById('ev-aviso-status');
            if (avisoEl) avisoEl.style.display = 'none';
            document.querySelectorAll('.ev-chk-pesq, .ev-chk-sup, .ev-chk-vis').forEach(c => {
                c.checked = false;
                c.disabled = false;
                if (c.parentElement) { c.parentElement.style.opacity = '1'; c.parentElement.style.cursor = 'pointer'; }
            });
            modal.classList.add('active');
            modal.style.setProperty('display', 'flex', 'important');
            fetch('index.php?ajax_vinculos_pesquisa=1&idPesquisa=' + encodeURIComponent(idPesquisa))
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.success) {
                        alert((data && data.message) || 'Erro ao carregar vínculos.');
                        fecharModalEditarVinculosPesquisa();
                        return;
                    }
                    document.getElementById('modal-ev-titulo').textContent = '✏️ Editar Pesquisa — ' + (data.pesquisaNome || ('Pesquisa #' + idPesquisa));
                    if (document.getElementById('ev_nome')) document.getElementById('ev_nome').value = data.pesquisaNome || '';
                    if (document.getElementById('ev_tipoTransporte')) document.getElementById('ev_tipoTransporte').value = data.tipoTransporte || 'stco';
                    if (document.getElementById('ev_viagem')) document.getElementById('ev_viagem').value = data.viagem || '';
                    if (document.getElementById('ev_modoContagem')) document.getElementById('ev_modoContagem').value = data.modoContagem || 'livre';
                    if (document.getElementById('ev_observacaoGeral')) document.getElementById('ev_observacaoGeral').value = data.observacaoGeral || '';
                    const setP = new Set((data.pesquisadores || []).map(Number));
                    const setS = new Set((data.supervisores || []).map(Number));
                    const setV = new Set((data.visualizadores || []).map(Number));
                    document.querySelectorAll('.ev-chk-pesq').forEach(c => {
                        c.checked = setP.has(Number(c.value));
                    });
                    document.querySelectorAll('.ev-chk-sup').forEach(c => {
                        c.checked = setS.has(Number(c.value));
                    });
                    document.querySelectorAll('.ev-chk-vis').forEach(c => { c.checked = setV.has(Number(c.value)); });
                });
        }
        function fecharModalEditarVinculosPesquisa() {
            const modal = document.getElementById('modalEditarVinculosPesquisa');
            if (modal) { modal.classList.remove('active'); modal.style.display = 'none'; }
        }
        function salvarVinculosPesquisa() {
            const idPesq = document.getElementById('ev_idPesquisa')?.value || '';
            if (!idPesq) return;
            const fd = new FormData();
            fd.append('action', 'editar_vinculos_pesquisa');
            fd.append('idPesquisa', idPesq);
            if (document.getElementById('ev_nome')) fd.append('nome', document.getElementById('ev_nome').value);
            if (document.getElementById('ev_tipoTransporte')) fd.append('tipoTransporte', document.getElementById('ev_tipoTransporte').value);
            if (document.getElementById('ev_viagem')) fd.append('viagem', document.getElementById('ev_viagem').value);
            if (document.getElementById('ev_modoContagem')) fd.append('modoContagem', document.getElementById('ev_modoContagem').value);
            if (document.getElementById('ev_observacaoGeral')) fd.append('observacaoGeral', document.getElementById('ev_observacaoGeral').value);
            document.querySelectorAll('.ev-chk-pesq:checked').forEach(c => fd.append('pesquisadores[]', c.value));
            document.querySelectorAll('.ev-chk-sup:checked').forEach(c => fd.append('supervisores[]', c.value));
            document.querySelectorAll('.ev-chk-vis:checked').forEach(c => fd.append('visualizadores[]', c.value));
            fd.append('ajax', '1');
            fetch('index.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data && data.success) {
                        alert(data.message || 'Vínculos atualizados!');
                        window.location.href = 'index.php?tab=historico';
                    } else {
                        alert((data && data.message) || 'Erro ao salvar vínculos.');
                    }
                });
        }
        document.addEventListener('DOMContentLoaded', function() {
            const p = new URLSearchParams(window.location.search);
            const evId = p.get('editar_vinculos');
            if (evId) {
                if (typeof cbAlternarVisaoDashboard === 'function') cbAlternarVisaoDashboard('pesquisas');
                abrirModalEditarVinculosPesquisa(evId);
            }
        });
    </script>
    <?php endif; ?>
</body>
</html>