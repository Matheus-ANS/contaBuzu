<?php
@ini_set('display_errors', '1');
@ini_set('display_startup_errors', '1');
session_start();

// Proteção da página: requer login e privilégio de administrador
if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'db.php';

// Validação estrita do privilégio de administrador e status ativo diretamente no banco de dados
try {
    $stmtAdminCheck = $pdo->prepare("SELECT acesso, cargo, nome, login, ativo FROM cb_usuarios WHERE idusuarios = ? LIMIT 1");
    $stmtAdminCheck->execute([$_SESSION['usuario_id']]);
    $userDbData = $stmtAdminCheck->fetch();

    if (!$userDbData || (int)$userDbData['acesso'] !== 1 || (isset($userDbData['ativo']) && (int)$userDbData['ativo'] === 0)) {
        session_unset();
        session_destroy();
        header('Location: login.php?erro=inativo');
        exit;
    }

    // Sincroniza sessão com dados verificados do banco
    $_SESSION['acesso'] = (int)$userDbData['acesso'];
    $_SESSION['cargo']  = isset($userDbData['cargo']) ? $userDbData['cargo'] : '';
    $_SESSION['nome']   = $userDbData['nome'];
    $_SESSION['login']  = $userDbData['login'];
    $_SESSION['ativo']  = (int)$userDbData['ativo'];
} catch (PDOException $e) {
    // Nega o acesso por segurança em caso de falha de conexão ou erro no banco
    header('Location: index.php');
    exit;
}

$loggedNome   = $_SESSION['nome'];
$loggedLogin  = $_SESSION['login'];
$loggedAcesso = (int)$_SESSION['acesso'];
$isAdmin      = true;

// Gerar iniciais do usuário para o avatar
$nameParts = explode(' ', trim((string)$loggedNome));
$initials = '';
if (count($nameParts) > 0 && $nameParts[0] !== '') {
    $initials = strtoupper(substr($nameParts[0], 0, 1));
    if (count($nameParts) > 1) {
        $initials .= strtoupper(substr($nameParts[count($nameParts) - 1], 0, 1));
    }
}
if (!$initials) $initials = 'ADM';

$mensagemSucesso = '';
$mensagemErro = '';

$activeTab = 'tab-linhas';

// Helper para identificar a tabela real que possui dados ou existe (singular vs plural)
$getRealTable = function($tableSingular, $tablePlural) use ($pdo) {
    try {
        $cleanS = preg_replace('/^cb_/', '', $tableSingular);
        $cleanP = preg_replace('/^cb_/', '', $tablePlural);
        $candidates = [
            'cb_' . $cleanS,
            'cb_' . $cleanP,
            $tableSingular,
            $tablePlural
        ];
        foreach ($candidates as $cand) {
            $st = $pdo->query("SHOW TABLES LIKE '$cand'");
            if ($st && count($st->fetchAll()) > 0) {
                return $cand;
            }
        }
    } catch (\Exception $e) {}
    return 'cb_' . preg_replace('/^cb_/', '', $tableSingular);
};

// Helper seguro para obter colunas da tabela linha
$getColsLinha = function() use ($pdo) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM cb_linha");
        if ($stmt) {
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
    } catch (\PDOException $e) {
    } catch (\Exception $e) {
    }
    return array();
};

$formatNumeroLinha = function($val) {
    $val = strtoupper(trim((string)$val));
    if ($val === '') return '';
    $alnum = preg_replace('/[^A-Z0-9]/', '', $val);
    if (strlen($alnum) >= 6) {
        return substr($alnum, 0, 4) . '-' . substr($alnum, 4, 2);
    } elseif (strlen($alnum) > 0) {
        $padded = str_pad($alnum, 6, '0', STR_PAD_LEFT);
        return substr($padded, 0, 4) . '-' . substr($padded, 4, 2);
    }
    return $val;
};

$formatDescricaoLinha = function($val) {
    return mb_strtoupper(trim((string)$val), 'UTF-8');
};

// Helper para detecção automática de delimitador CSV
$detectCsvDelimiter = function($filepath) {
    $delimiters = [';', ',', "\t", '|'];
    $handle = @fopen($filepath, 'r');
    if (!$handle) return ';';
    $counts = [';' => 0, ',' => 0, "\t" => 0, '|' => 0];
    $linesRead = 0;
    while (($line = fgets($handle)) !== false && $linesRead < 6) {
        $line = preg_replace('/^\xEF\xBB\xBF/', '', trim($line));
        if ($line === '') continue;
        foreach ($delimiters as $d) {
            $parts = str_getcsv($line, $d);
            if (count($parts) > 1) {
                $counts[$d] += count($parts);
            }
        }
        $linesRead++;
    }
    fclose($handle);
    arsort($counts);
    $best = key($counts);
    return ($counts[$best] > 0) ? $best : ';';
};

// ==========================================
// PROCESSAMENTO DE AÇÕES (CRUD)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if (!empty($_POST['active_tab'])) {
        $activeTab = trim($_POST['active_tab']);
    } elseif (!empty($action)) {
        if (strpos($action, 'linha') !== false) $activeTab = 'tab-linhas';
        elseif (strpos($action, 'local') !== false) $activeTab = 'tab-locais';
        elseif (strpos($action, 'usuario') !== false) $activeTab = 'tab-usuarios';
        elseif (strpos($action, 'veiculo') !== false) $activeTab = 'tab-veiculos';
        elseif (strpos($action, 'empresa') !== false) $activeTab = 'tab-empresas';
        elseif (strpos($action, 'sistema') !== false) $activeTab = 'tab-sistemas';
    }

    try {
        // --- TABELA: LINHA ---
        if ($action === 'create_linha') {
            $rawNumero = isset($_POST['numero']) ? strtoupper(trim((string)$_POST['numero'])) : '';
            $alnumNum  = preg_replace('/[^A-Z0-9]/', '', $rawNumero);
            $numero    = $formatNumeroLinha($rawNumero);
            $descricao = isset($_POST['descricao']) ? $formatDescricaoLinha($_POST['descricao']) : (isset($_POST['linha']) ? $formatDescricaoLinha($_POST['linha']) : '');
            $ativo     = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            if ($rawNumero !== '' && strlen($alnumNum) !== 6) {
                $mensagemErro = "O número da linha deve seguir o formato XXXX-XX (6 caracteres entre números ou letras, ex: 0101-00 ou A102-B1).";
            } elseif ($numero !== '' || $descricao !== '') {
                $colsLinha = $getColsLinha();
                if (in_array('numero', $colsLinha) && in_array('descricao', $colsLinha)) {
                    if (in_array('linha', $colsLinha)) {
                        $stmt = $pdo->prepare("INSERT INTO cb_linha (numero, descricao, linha, ativo) VALUES (:numero, :descricao, :linha, :ativo)");
                        $stmt->execute([
                            ':numero'    => $numero,
                            ':descricao' => $descricao,
                            ':linha'     => $descricao !== '' ? $descricao : $numero,
                            ':ativo'     => $ativo
                        ]);
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO cb_linha (numero, descricao, ativo) VALUES (:numero, :descricao, :ativo)");
                        $stmt->execute([
                            ':numero'    => $numero,
                            ':descricao' => $descricao,
                            ':ativo'     => $ativo
                        ]);
                    }
                } else {
                    $valLinha = ($numero !== '' ? $numero . ' - ' : '') . $descricao;
                    $stmt = $pdo->prepare("INSERT INTO cb_linha (linha, ativo) VALUES (:linha, :ativo)");
                    $stmt->execute([':linha' => $valLinha, ':ativo' => $ativo]);
                }
                $mensagemSucesso = "Linha " . ($numero !== '' ? "nº $numero " : "") . ($descricao !== '' ? "'$descricao' " : "") . "cadastrada com sucesso!";
            } else {
                $mensagemErro = "Preencha o número ou a descrição da Linha.";
            }
        } elseif ($action === 'update_linha') {
            $idLinha   = (int)$_POST['idLinha'];
            $rawNumero = isset($_POST['numero']) ? strtoupper(trim((string)$_POST['numero'])) : '';
            $alnumNum  = preg_replace('/[^A-Z0-9]/', '', $rawNumero);
            $numero    = $formatNumeroLinha($rawNumero);
            $descricao = isset($_POST['descricao']) ? $formatDescricaoLinha($_POST['descricao']) : (isset($_POST['linha']) ? $formatDescricaoLinha($_POST['linha']) : '');
            $ativo     = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            if ($rawNumero !== '' && strlen($alnumNum) !== 6) {
                $mensagemErro = "O número da linha deve seguir o formato XXXX-XX (6 caracteres entre números ou letras, ex: 0101-00 ou A102-B1).";
            } elseif ($idLinha > 0 && ($numero !== '' || $descricao !== '')) {
                $colsLinha = $getColsLinha();
                if (in_array('numero', $colsLinha) && in_array('descricao', $colsLinha)) {
                    if (in_array('linha', $colsLinha)) {
                        $stmt = $pdo->prepare("UPDATE cb_linha SET numero = :numero, descricao = :descricao, linha = :linha, ativo = :ativo WHERE idLinha = :id");
                        $stmt->execute([
                            ':numero'    => $numero,
                            ':descricao' => $descricao,
                            ':linha'     => $descricao !== '' ? $descricao : $numero,
                            ':ativo'     => $ativo,
                            ':id'        => $idLinha
                        ]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE cb_linha SET numero = :numero, descricao = :descricao, ativo = :ativo WHERE idLinha = :id");
                        $stmt->execute([
                            ':numero'    => $numero,
                            ':descricao' => $descricao,
                            ':ativo'     => $ativo,
                            ':id'        => $idLinha
                        ]);
                    }
                } else {
                    $valLinha = ($numero !== '' ? $numero . ' - ' : '') . $descricao;
                    $stmt = $pdo->prepare("UPDATE cb_linha SET linha = :linha, ativo = :ativo WHERE idLinha = :id");
                    $stmt->execute([':linha' => $valLinha, ':ativo' => $ativo, ':id' => $idLinha]);
                }
                $mensagemSucesso = "Linha ID #$idLinha atualizada com sucesso!";
            }
        } elseif ($action === 'delete_linha') {
            $idLinha = (int)$_POST['idLinha'];
            if ($idLinha > 0) {
                $stmt = $pdo->prepare("DELETE FROM cb_linha WHERE idLinha = :id");
                $stmt->execute([':id' => $idLinha]);
                $mensagemSucesso = "Linha ID #$idLinha removida com sucesso!";
            }
        } elseif ($action === 'import_csv_linhas') {
            $file = isset($_FILES['csv_file']) ? $_FILES['csv_file'] : null;
            $delimChoice = isset($_POST['delimiter']) ? $_POST['delimiter'] : 'auto';

            if (!$file || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
                $mensagemErro = "Por favor, selecione um arquivo CSV válido para carregar.";
            } else {
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                if ($ext !== 'csv' && $ext !== 'txt') {
                    $mensagemErro = "O arquivo enviado deve ter extensão .csv";
                } else {
                    $delimiter = ';';
                    if ($delimChoice === 'auto') {
                        $delimiter = $detectCsvDelimiter($file['tmp_name']);
                    } elseif ($delimChoice === 'tab' || $delimChoice === "\t") {
                        $delimiter = "\t";
                    } elseif (in_array($delimChoice, [';', ',', '|'])) {
                        $delimiter = $delimChoice;
                    }

                    $rawContent = file_get_contents($file['tmp_name']);
                    $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent);
                    if (!mb_check_encoding($rawContent, 'UTF-8')) {
                        $rawContent = mb_convert_encoding($rawContent, 'UTF-8', 'ISO-8859-1, WINDOWS-1252, ASCII');
                    }

                    $stream = fopen('php://memory', 'r+');
                    fwrite($stream, $rawContent);
                    rewind($stream);

                    $existingDbNumbers = [];
                    $stmtDbN = $pdo->query("SELECT numero FROM cb_linha WHERE numero IS NOT NULL AND numero != ''");
                    while ($rowN = $stmtDbN->fetch(PDO::FETCH_ASSOC)) {
                        $c = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string)$rowN['numero'])));
                        if ($c !== '') $existingDbNumbers[$c] = true;
                    }

                    $firstRow = fgetcsv($stream, 0, $delimiter);
                    if ($firstRow === false || empty($firstRow)) {
                        $mensagemErro = "O arquivo CSV selecionado está vazio.";
                    } else {
                        $colMap = [];
                        $isHeader = false;
                        foreach ($firstRow as $idx => $cell) {
                            $cleanCell = strtolower(trim(preg_replace('/[^a-zA-Z0-9]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', (string)$cell))));
                            if (in_array($cleanCell, ['numero', 'num', 'codlinha', 'nlinha', 'numlinha', 'numerodalinha'])) {
                                $colMap['numero'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['descricao', 'desc', 'nomelinha', 'nome', 'linha', 'itinerario', 'descricaodalinha'])) {
                                $colMap['descricao'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['capacidade', 'lotacao', 'lugares', 'cap'])) {
                                $colMap['capacidade'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['ativo', 'status', 'situacao'])) {
                                $colMap['ativo'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['id', 'idlinha', 'id_linha', 'codigo', 'cod'])) {
                                $colMap['id'] = $idx;
                                $isHeader = true;
                            }
                        }

                        $dataRows = [];
                        if (!$isHeader) {
                            $dataRows[] = $firstRow;
                            if (count($firstRow) >= 3 && is_numeric($firstRow[0]) && strlen(trim($firstRow[0])) <= 4 && !preg_match('/^[0-9]{4}-[0-9]{2}$/', trim($firstRow[0]))) {
                                $colMap = ['id' => 0, 'numero' => 1, 'descricao' => 2];
                                if (isset($firstRow[3])) $colMap['ativo'] = 3;
                            } else {
                                $colMap = ['numero' => 0, 'descricao' => 1];
                                if (isset($firstRow[2])) $colMap['ativo'] = 2;
                            }
                        } else {
                            if (!isset($colMap['numero'])) {
                                foreach ($firstRow as $idx => $v) {
                                    if (!isset($colMap['id']) || $idx !== $colMap['id']) {
                                        $colMap['numero'] = $idx;
                                        break;
                                    }
                                }
                            }
                            if (!isset($colMap['descricao'])) {
                                foreach ($firstRow as $idx => $v) {
                                    if ((!isset($colMap['id']) || $idx !== $colMap['id']) && (!isset($colMap['numero']) || $idx !== $colMap['numero'])) {
                                        $colMap['descricao'] = $idx;
                                        break;
                                    }
                                }
                            }
                        }

                        while (($row = fgetcsv($stream, 0, $delimiter)) !== false) {
                            $dataRows[] = $row;
                        }
                        fclose($stream);

                        $colsLinha = $getColsLinha();
                        $hasLinhaCol = in_array('linha', $colsLinha);
                        if ($hasLinhaCol) {
                            $stmtInsert = $pdo->prepare("INSERT INTO cb_linha (numero, descricao, linha, ativo) VALUES (:numero, :descricao, :linha, :ativo)");
                        } else {
                            $stmtInsert = $pdo->prepare("INSERT INTO cb_linha (numero, descricao, ativo) VALUES (:numero, :descricao, :ativo)");
                        }

                        $inserted = 0;
                        $ignoredDuplicates = 0;
                        $ignoredInvalid = 0;
                        $seenInCsv = [];

                        foreach ($dataRows as $r) {
                            if (empty($r) || (count($r) === 1 && trim((string)$r[0]) === '')) continue;

                            $rawNum  = isset($colMap['numero'], $r[$colMap['numero']]) ? trim((string)$r[$colMap['numero']]) : '';
                            $rawDesc = isset($colMap['descricao'], $r[$colMap['descricao']]) ? trim((string)$r[$colMap['descricao']]) : '';
                            $rawAtv  = isset($colMap['ativo'], $r[$colMap['ativo']]) ? trim((string)$r[$colMap['ativo']]) : '1';

                            $alnumNum = preg_replace('/[^A-Z0-9]/', '', strtoupper($rawNum));
                            if ($alnumNum === '') {
                                $ignoredInvalid++;
                                continue;
                            }

                            $numeroFormatado = $formatNumeroLinha($rawNum);
                            $alnumFormatado  = preg_replace('/[^A-Z0-9]/', '', strtoupper($numeroFormatado));

                            if (isset($existingDbNumbers[$alnumNum]) || isset($existingDbNumbers[$alnumFormatado]) || isset($seenInCsv[$alnumNum]) || isset($seenInCsv[$alnumFormatado])) {
                                $ignoredDuplicates++;
                                continue;
                            }

                            $seenInCsv[$alnumNum] = true;
                            $seenInCsv[$alnumFormatado] = true;

                            $descricao = $formatDescricaoLinha($rawDesc);
                            $ativo = in_array(strtolower($rawAtv), ['0', 'inativo', 'nao', 'não', 'n', 'false', 'f']) ? 0 : 1;

                            if ($hasLinhaCol) {
                                $stmtInsert->execute([
                                    ':numero'    => $numeroFormatado,
                                    ':descricao' => $descricao,
                                    ':linha'     => ($descricao !== '' ? $descricao : $numeroFormatado),
                                    ':ativo'     => $ativo
                                ]);
                            } else {
                                $stmtInsert->execute([
                                    ':numero'    => $numeroFormatado,
                                    ':descricao' => $descricao,
                                    ':ativo'     => $ativo
                                ]);
                            }
                            $inserted++;
                        }

                        if ($inserted > 0) {
                            $mensagemSucesso = "Importação de Linhas realizada com sucesso! $inserted novo(s) registro(s) adicionado(s)." .
                                ($ignoredDuplicates > 0 ? " $ignoredDuplicates registro(s) repetido(s) foram ignorados." : "") .
                                ($ignoredInvalid > 0 ? " $ignoredInvalid registro(s) com número inválido foram descartados." : "");
                        } else {
                            if ($ignoredDuplicates > 0) {
                                $mensagemSucesso = "Nenhum novo registro adicionado: todas as $ignoredDuplicates linha(s) do arquivo já estão cadastradas no banco ou eram repetidas.";
                            } elseif ($ignoredInvalid > 0) {
                                $mensagemErro = "Nenhum registro adicionado: $ignoredInvalid linha(s) continham número inválido ou em branco.";
                            } else {
                                $mensagemErro = "Nenhuma linha válida encontrada no arquivo CSV.";
                            }
                        }
                    }
                }
            }
        }

        // --- TABELA: LOCAIS ---
        elseif ($action === 'create_local') {
            $local  = trim($_POST['local']);
            $regiao = trim($_POST['regiao']);
            $ativo  = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            if ($local !== '' && $regiao !== '') {
                $stmt = $pdo->prepare("INSERT INTO cb_locais (local, regiao, ativo) VALUES (:local, :regiao, :ativo)");
                $stmt->execute([':local' => $local, ':regiao' => $regiao, ':ativo' => $ativo]);
                $mensagemSucesso = "Local '$local' cadastrado com sucesso!";
            } else {
                $mensagemErro = "Preencha todos os campos do Local.";
            }
        } elseif ($action === 'update_local') {
            $idLocal = (int)$_POST['idLocal'];
            $local   = trim($_POST['local']);
            $regiao  = trim($_POST['regiao']);
            $ativo   = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            if ($idLocal > 0 && $local !== '' && $regiao !== '') {
                $stmt = $pdo->prepare("UPDATE cb_locais SET local = :local, regiao = :regiao, ativo = :ativo WHERE idLocal = :id");
                $stmt->execute([':local' => $local, ':regiao' => $regiao, ':ativo' => $ativo, ':id' => $idLocal]);
                $mensagemSucesso = "Local ID #$idLocal atualizado com sucesso!";
            }
        } elseif ($action === 'delete_local') {
            $idLocal = (int)$_POST['idLocal'];
            if ($idLocal > 0) {
                $stmt = $pdo->prepare("DELETE FROM cb_locais WHERE idLocal = :id");
                $stmt->execute([':id' => $idLocal]);
                $mensagemSucesso = "Local ID #$idLocal removido com sucesso!";
            }
        }

        // --- TABELA: USUÁRIOS ---
        elseif ($action === 'create_usuario') {
            $nome   = trim($_POST['nome']);
            $login  = trim($_POST['login']);
            $senha  = $_POST['senha'];
            $email  = trim($_POST['email']);
            $acesso = (int)$_POST['acesso'];
            $cargoMap = [1 => 'Administrador', 2 => 'Coordenador', 3 => 'Visualizador', 4 => 'Supervisor'];
            $cargo  = $cargoMap[$acesso] ?? 'Pesquisador';
            $ativo  = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            
            if ($nome !== '' && $login !== '' && $senha !== '' && $email !== '') {
                $hashSenha = password_hash($senha, PASSWORD_DEFAULT);
                $dataNow = date('Y-m-d H:i:s');
                $stmt = $pdo->prepare("INSERT INTO cb_usuarios (nome, login, senha, email, data, acesso, cargo, ativo) VALUES (:nome, :login, :senha, :email, :data, :acesso, :cargo, :ativo)");
                $stmt->execute([
                    ':nome'   => $nome,
                    ':login'  => $login,
                    ':senha'  => $hashSenha,
                    ':email'  => $email,
                    ':data'   => $dataNow,
                    ':acesso' => $acesso,
                    ':cargo'  => $cargo,
                    ':ativo'  => $ativo
                ]);
                $mensagemSucesso = "Usuário '$login' cadastrado com sucesso!";
            } else {
                $mensagemErro = "Preencha todos os campos do usuário.";
            }
        } elseif ($action === 'update_usuario') {
            $idusuarios = (int)$_POST['idusuarios'];
            $nome       = trim($_POST['nome']);
            $login      = trim($_POST['login']);
            $email      = trim($_POST['email']);
            $acesso     = (int)$_POST['acesso'];
            $cargoMap   = [1 => 'Administrador', 2 => 'Coordenador', 3 => 'Visualizador', 4 => 'Supervisor'];
            $cargo      = $cargoMap[$acesso] ?? 'Pesquisador';
            $ativo      = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            $senha      = $_POST['senha'];

            if ($idusuarios > 0 && $nome !== '' && $login !== '' && $email !== '') {
                if (!empty($senha)) {
                    $hashSenha = password_hash($senha, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE cb_usuarios SET nome = :nome, login = :login, senha = :senha, email = :email, acesso = :acesso, cargo = :cargo, ativo = :ativo WHERE idusuarios = :id");
                    $stmt->execute([
                        ':nome'   => $nome,
                        ':login'  => $login,
                        ':senha'  => $hashSenha,
                        ':email'  => $email,
                        ':acesso' => $acesso,
                        ':cargo'  => $cargo,
                        ':ativo'  => $ativo,
                        ':id'     => $idusuarios
                    ]);
                } else {
                    $stmt = $pdo->prepare("UPDATE cb_usuarios SET nome = :nome, login = :login, email = :email, acesso = :acesso, cargo = :cargo, ativo = :ativo WHERE idusuarios = :id");
                    $stmt->execute([
                        ':nome'   => $nome,
                        ':login'  => $login,
                        ':email'  => $email,
                        ':acesso' => $acesso,
                        ':cargo'  => $cargo,
                        ':ativo'  => $ativo,
                        ':id'     => $idusuarios
                    ]);
                }
                $mensagemSucesso = "Usuário ID #$idusuarios atualizado com sucesso!";
            }
        } elseif ($action === 'delete_usuario') {
            $idusuarios = (int)$_POST['idusuarios'];
            if ($idusuarios > 0) {
                $stmt = $pdo->prepare("DELETE FROM cb_usuarios WHERE idusuarios = :id");
                $stmt->execute([':id' => $idusuarios]);
                $mensagemSucesso = "Usuário ID #$idusuarios removido com sucesso!";
            }
        }

        // --- TABELA: VEÍCULO ---
        elseif ($action === 'create_veiculo' || $action === 'update_veiculo') {
            $idVeiculo = isset($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : 0;
            $nomePlaca = isset($_POST['placa']) && trim($_POST['placa']) !== '' ? trim($_POST['placa']) : (isset($_POST['prefixo']) ? trim($_POST['prefixo']) : '');
            
            // Valida e normaliza para o formato exigido: AAA - 9X99
            $vClean = strtoupper(trim((string)$nomePlaca));
            $limpo = preg_replace('/[^A-Z0-9]/', '', $vClean);
            $formatoValido = (strlen($limpo) === 7 && preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $limpo));

            if (!$formatoValido) {
                $mensagemErro = "O nome/placa do veículo deve seguir obrigatoriamente o formato AAA - 9X99 (ex: ABC - 1234 ou ABC - 1D23).";
            } else {
                $placaFormatada = substr($limpo, 0, 3) . ' - ' . substr($limpo, 3, 1) . substr($limpo, 4, 1) . substr($limpo, 5, 2);
                $prefixo = isset($_POST['prefixo']) && trim($_POST['prefixo']) !== '' ? trim($_POST['prefixo']) : $placaFormatada;
                $placa   = $placaFormatada;
                $ativo   = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
                $capacidadeRaw = isset($_POST['capacidade']) ? trim((string)$_POST['capacidade']) : '';
                $capacidade = ($capacidadeRaw !== '' && (int)$capacidadeRaw > 0) ? (int)$capacidadeRaw : null;
                $vTable  = $getRealTable('veiculo', 'veiculos');

                if ($action === 'create_veiculo') {
                    $stmt = $pdo->prepare("INSERT INTO `$vTable` (prefixo, placa, capacidade, ativo) VALUES (:prefixo, :placa, :capacidade, :ativo)");
                    $stmt->execute([':prefixo' => $prefixo, ':placa' => $placa, ':capacidade' => $capacidade, ':ativo' => $ativo]);
                    $mensagemSucesso = "Veículo '$placaFormatada' cadastrado com sucesso!";
                } else {
                    if ($idVeiculo > 0) {
                        $stmt = $pdo->prepare("UPDATE `$vTable` SET prefixo = :prefixo, placa = :placa, capacidade = :capacidade, ativo = :ativo WHERE idVeiculo = :id");
                        $stmt->execute([':prefixo' => $prefixo, ':placa' => $placa, ':capacidade' => $capacidade, ':ativo' => $ativo, ':id' => $idVeiculo]);
                        $mensagemSucesso = "Veículo '$placaFormatada' atualizado com sucesso!";
                    } else {
                        $mensagemErro = "ID do veículo inválido para edição.";
                    }
                }
            }
        } elseif ($action === 'delete_veiculo') {
            $idVeiculo = isset($_POST['idVeiculo']) ? (int)$_POST['idVeiculo'] : 0;
            if ($idVeiculo > 0) {
                $vTable = $getRealTable('veiculo', 'veiculos');
                $stmt = $pdo->prepare("DELETE FROM `$vTable` WHERE idVeiculo = :id");
                $stmt->execute([':id' => $idVeiculo]);
                $mensagemSucesso = "Veículo ID #$idVeiculo removido com sucesso!";
            }
        } elseif ($action === 'import_csv_veiculos') {
            $file = isset($_FILES['csv_file']) ? $_FILES['csv_file'] : null;
            $delimChoice = isset($_POST['delimiter']) ? $_POST['delimiter'] : 'auto';

            if (!$file || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
                $mensagemErro = "Por favor, selecione um arquivo CSV válido para carregar.";
            } else {
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                if ($ext !== 'csv' && $ext !== 'txt') {
                    $mensagemErro = "O arquivo enviado deve ter extensão .csv";
                } else {
                    $delimiter = ';';
                    if ($delimChoice === 'auto') {
                        $delimiter = $detectCsvDelimiter($file['tmp_name']);
                    } elseif ($delimChoice === 'tab' || $delimChoice === "\t") {
                        $delimiter = "\t";
                    } elseif (in_array($delimChoice, [';', ',', '|'])) {
                        $delimiter = $delimChoice;
                    }

                    $rawContent = file_get_contents($file['tmp_name']);
                    $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent);
                    if (!mb_check_encoding($rawContent, 'UTF-8')) {
                        $rawContent = mb_convert_encoding($rawContent, 'UTF-8', 'ISO-8859-1, WINDOWS-1252, ASCII');
                    }

                    $stream = fopen('php://memory', 'r+');
                    fwrite($stream, $rawContent);
                    rewind($stream);

                    $vTable = $getRealTable('veiculo', 'veiculos');
                    $existingDbPlacas = [];
                    $stmtDbV = $pdo->query("SELECT placa, prefixo FROM `$vTable`");
                    while ($rowV = $stmtDbV->fetch(PDO::FETCH_ASSOC)) {
                        $cP = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string)$rowV['placa'])));
                        $cPref = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string)$rowV['prefixo'])));
                        if ($cP !== '') $existingDbPlacas[$cP] = true;
                        if ($cPref !== '') $existingDbPlacas[$cPref] = true;
                    }

                    $firstRow = fgetcsv($stream, 0, $delimiter);
                    if ($firstRow === false || empty($firstRow)) {
                        $mensagemErro = "O arquivo CSV selecionado está vazio.";
                    } else {
                        $colMap = [];
                        $isHeader = false;
                        foreach ($firstRow as $idx => $cell) {
                            $cleanCell = strtolower(trim(preg_replace('/[^a-zA-Z0-9]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', (string)$cell))));
                            if (in_array($cleanCell, ['placa', 'nomeplaca', 'placadoveiculo', 'placaveiculo', 'veiculo'])) {
                                $colMap['placa'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['prefixo', 'carro', 'ordem', 'prefixoveiculo'])) {
                                $colMap['prefixo'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['capacidade', 'lotacao', 'lugares', 'cap'])) {
                                $colMap['capacidade'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['ativo', 'status', 'situacao'])) {
                                $colMap['ativo'] = $idx;
                                $isHeader = true;
                            } elseif (in_array($cleanCell, ['id', 'idveiculo', 'id_veiculo', 'codigo', 'cod'])) {
                                $colMap['id'] = $idx;
                                $isHeader = true;
                            }
                        }

                        $dataRows = [];
                        if (!$isHeader) {
                            $dataRows[] = $firstRow;
                            if (count($firstRow) >= 3 && is_numeric($firstRow[0]) && strlen(trim($firstRow[0])) <= 4) {
                                $colMap = ['id' => 0, 'placa' => 1, 'prefixo' => 2];
                                if (isset($firstRow[3])) $colMap['ativo'] = 3;
                            } else {
                                $colMap = ['placa' => 0];
                                if (isset($firstRow[1])) $colMap['prefixo'] = 1;
                                if (isset($firstRow[2])) $colMap['ativo'] = 2;
                            }
                        } else {
                            if (!isset($colMap['placa']) && isset($colMap['prefixo'])) {
                                $colMap['placa'] = $colMap['prefixo'];
                            } elseif (!isset($colMap['placa'])) {
                                foreach ($firstRow as $idx => $v) {
                                    if (!isset($colMap['id']) || $idx !== $colMap['id']) {
                                        $colMap['placa'] = $idx;
                                        break;
                                    }
                                }
                            }
                        }

                        while (($row = fgetcsv($stream, 0, $delimiter)) !== false) {
                            $dataRows[] = $row;
                        }
                        fclose($stream);

                        $stmtInsert = $pdo->prepare("INSERT INTO `$vTable` (prefixo, placa, capacidade, ativo) VALUES (:prefixo, :placa, :capacidade, :ativo)");

                        $inserted = 0;
                        $ignoredDuplicates = 0;
                        $ignoredInvalid = 0;
                        $seenInCsv = [];

                        foreach ($dataRows as $r) {
                            if (empty($r) || (count($r) === 1 && trim((string)$r[0]) === '')) continue;

                            $rawPlaca   = isset($colMap['placa'], $r[$colMap['placa']]) ? trim((string)$r[$colMap['placa']]) : '';
                            $rawPrefixo = isset($colMap['prefixo'], $r[$colMap['prefixo']]) ? trim((string)$r[$colMap['prefixo']]) : '';
                            $rawCap     = isset($colMap['capacidade'], $r[$colMap['capacidade']]) ? trim((string)$r[$colMap['capacidade']]) : '';
                            $rawAtv     = isset($colMap['ativo'], $r[$colMap['ativo']]) ? trim((string)$r[$colMap['ativo']]) : '1';

                            if ($rawPlaca === '' && $rawPrefixo !== '') {
                                $rawPlaca = $rawPrefixo;
                            }

                            $limpoPlaca = preg_replace('/[^A-Z0-9]/', '', strtoupper($rawPlaca));
                            $formatoValido = (strlen($limpoPlaca) === 7 && preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $limpoPlaca));

                            if (!$formatoValido) {
                                $ignoredInvalid++;
                                continue;
                            }

                            $placaFormatada = substr($limpoPlaca, 0, 3) . ' - ' . substr($limpoPlaca, 3, 1) . substr($limpoPlaca, 4, 1) . substr($limpoPlaca, 5, 2);

                            if (isset($existingDbPlacas[$limpoPlaca]) || isset($seenInCsv[$limpoPlaca])) {
                                $ignoredDuplicates++;
                                continue;
                            }

                            $seenInCsv[$limpoPlaca] = true;

                            $prefixo = ($rawPrefixo !== '') ? $rawPrefixo : $placaFormatada;
                            $capacidade = ($rawCap !== '' && (int)$rawCap > 0) ? (int)$rawCap : null;
                            $ativo = in_array(strtolower($rawAtv), ['0', 'inativo', 'nao', 'não', 'n', 'false', 'f']) ? 0 : 1;

                            $stmtInsert->execute([
                                ':prefixo'    => $prefixo,
                                ':placa'      => $placaFormatada,
                                ':capacidade' => $capacidade,
                                ':ativo'      => $ativo
                            ]);
                            $inserted++;
                        }

                        if ($inserted > 0) {
                            $mensagemSucesso = "Importação de Veículos realizada com sucesso! $inserted novo(s) registro(s) adicionado(s)." .
                                ($ignoredDuplicates > 0 ? " $ignoredDuplicates registro(s) repetido(s) foram ignorados." : "") .
                                ($ignoredInvalid > 0 ? " $ignoredInvalid veículo(s) descartado(s) por placa fora do formato (ex: AAA - 9X99)." : "");
                        } else {
                            if ($ignoredDuplicates > 0) {
                                $mensagemSucesso = "Nenhum novo registro adicionado: todas as $ignoredDuplicates placa(s) do arquivo já estão cadastradas no banco ou eram repetidas.";
                            } elseif ($ignoredInvalid > 0) {
                                $mensagemErro = "Nenhum veículo adicionado: $ignoredInvalid linha(s) continham placa fora do padrão exigido (AAA - 9X99).";
                            } else {
                                $mensagemErro = "Nenhum registro válido encontrado no arquivo CSV.";
                            }
                        }
                    }
                }
            }
        }

        // --- TABELA: EMPRESAS / EMPRESA ---
        elseif ($action === 'create_empresa') {
            $nome      = trim($_POST['nome']);
            $idSistema = !empty($_POST['idSistema']) ? (int)$_POST['idSistema'] : null;
            if ($nome !== '') {
                $empTable = $getRealTable('empresa', 'empresas');

                $colsEmpresa = [];
                try {
                    $st = $pdo->query("SHOW COLUMNS FROM `$empTable`");
                    if ($st) $colsEmpresa = $st->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Exception $e) {}

                $nameCol = in_array('nome', $colsEmpresa) ? 'nome' : (in_array('empresa', $colsEmpresa) ? 'empresa' : (!empty($colsEmpresa[1]) ? $colsEmpresa[1] : 'nome'));
                
                $fkCol = null;
                if (in_array('idSistema', $colsEmpresa)) $fkCol = 'idSistema';
                elseif (in_array('id_sistema', $colsEmpresa)) $fkCol = 'id_sistema';
                elseif (in_array('idsistema', $colsEmpresa)) $fkCol = 'idsistema';
                elseif (in_array('sistema', $colsEmpresa)) $fkCol = 'sistema';
                else {
                    try {
                        $pdo->exec("ALTER TABLE `$empTable` ADD COLUMN idSistema INT NULL");
                        $fkCol = 'idSistema';
                    } catch (\Exception $e) {}
                }

                $fields = ["`$nameCol`"];
                $placeholders = [":nome"];
                $params = [':nome' => $nome];

                if ($fkCol) {
                    $fields[] = "`$fkCol`";
                    $placeholders[] = ":idSistema";
                    $params[':idSistema'] = ($idSistema && $idSistema > 0) ? $idSistema : null;
                }

                $sql = "INSERT INTO `$empTable` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $mensagemSucesso = "Empresa '$nome' cadastrada com sucesso!";
            } else {
                $mensagemErro = "Preencha o nome da empresa.";
            }
        } elseif ($action === 'update_empresa') {
            $idEmpresa = (int)$_POST['idEmpresa'];
            $nome      = trim($_POST['nome']);
            $idSistema = !empty($_POST['idSistema']) ? (int)$_POST['idSistema'] : null;
            if ($idEmpresa > 0 && $nome !== '') {
                $empTable = $getRealTable('empresa', 'empresas');

                $colsEmpresa = [];
                try {
                    $st = $pdo->query("SHOW COLUMNS FROM `$empTable`");
                    if ($st) $colsEmpresa = $st->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Exception $e) {}

                $idCol   = in_array('idEmpresa', $colsEmpresa) ? 'idEmpresa' : (in_array('id', $colsEmpresa) ? 'id' : (in_array('id_empresa', $colsEmpresa) ? 'id_empresa' : (!empty($colsEmpresa[0]) ? $colsEmpresa[0] : 'idEmpresa')));
                $nameCol = in_array('nome', $colsEmpresa) ? 'nome' : (in_array('empresa', $colsEmpresa) ? 'empresa' : (!empty($colsEmpresa[1]) ? $colsEmpresa[1] : 'nome'));
                
                $fkCol = null;
                if (in_array('idSistema', $colsEmpresa)) $fkCol = 'idSistema';
                elseif (in_array('id_sistema', $colsEmpresa)) $fkCol = 'id_sistema';
                elseif (in_array('idsistema', $colsEmpresa)) $fkCol = 'idsistema';
                elseif (in_array('sistema', $colsEmpresa)) $fkCol = 'sistema';
                else {
                    try {
                        $pdo->exec("ALTER TABLE `$empTable` ADD COLUMN idSistema INT NULL");
                        $fkCol = 'idSistema';
                    } catch (\Exception $e) {}
                }

                $setParts = ["`$nameCol` = :nome"];
                $params = [':nome' => $nome, ':id' => $idEmpresa];

                if ($fkCol) {
                    $setParts[] = "`$fkCol` = :idSistema";
                    $params[':idSistema'] = ($idSistema && $idSistema > 0) ? $idSistema : null;
                }

                $sql = "UPDATE `$empTable` SET " . implode(', ', $setParts) . " WHERE `$idCol` = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $mensagemSucesso = "Empresa ID #$idEmpresa atualizada com sucesso!";
            }
        } elseif ($action === 'delete_empresa') {
            $idEmpresa = (int)$_POST['idEmpresa'];
            if ($idEmpresa > 0) {
                $empTable = $getRealTable('empresa', 'empresas');

                $colsEmpresa = [];
                try {
                    $st = $pdo->query("SHOW COLUMNS FROM `$empTable`");
                    if ($st) $colsEmpresa = $st->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Exception $e) {}

                $idCol = in_array('idEmpresa', $colsEmpresa) ? 'idEmpresa' : (in_array('id', $colsEmpresa) ? 'id' : (in_array('id_empresa', $colsEmpresa) ? 'id_empresa' : (!empty($colsEmpresa[0]) ? $colsEmpresa[0] : 'idEmpresa')));

                $stmt = $pdo->prepare("DELETE FROM `$empTable` WHERE `$idCol` = :id");
                $stmt->execute([':id' => $idEmpresa]);
                $mensagemSucesso = "Empresa ID #$idEmpresa removida com sucesso!";
            }
        }

        // --- TABELA: SISTEMAS / SISTEMA ---
        elseif ($action === 'create_sistema') {
            $nome      = trim($_POST['nome']);
            $descricao = trim($_POST['descricao']);
            $ativo     = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            if ($nome !== '') {
                $sysTable = $getRealTable('sistema', 'sistemas');

                $colsSistema = [];
                try {
                    $st = $pdo->query("SHOW COLUMNS FROM `$sysTable`");
                    if ($st) $colsSistema = $st->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Exception $e) {}

                if (!in_array('descricao', $colsSistema)) {
                    try {
                        $pdo->exec("ALTER TABLE `$sysTable` ADD COLUMN descricao VARCHAR(255) NULL");
                        $colsSistema[] = 'descricao';
                    } catch (\Exception $e) {}
                }
                if (!in_array('ativo', $colsSistema)) {
                    try {
                        $pdo->exec("ALTER TABLE `$sysTable` ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
                        $colsSistema[] = 'ativo';
                    } catch (\Exception $e) {}
                }

                $nameCol = in_array('nomeSistema', $colsSistema) ? 'nomeSistema' : (in_array('nomSistema', $colsSistema) ? 'nomSistema' : (in_array('nome', $colsSistema) ? 'nome' : (in_array('sistema', $colsSistema) ? 'sistema' : (!empty($colsSistema[1]) ? $colsSistema[1] : 'nomeSistema'))));
                $hasDesc = in_array('descricao', $colsSistema);

                if ($hasDesc) {
                    $stmt = $pdo->prepare("INSERT INTO `$sysTable` (`$nameCol`, `descricao`, `ativo`) VALUES (:nome, :descricao, :ativo)");
                    $stmt->execute([':nome' => $nome, ':descricao' => $descricao, ':ativo' => $ativo]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO `$sysTable` (`$nameCol`, `ativo`) VALUES (:nome, :ativo)");
                    $stmt->execute([':nome' => $nome, ':ativo' => $ativo]);
                }
                $mensagemSucesso = "Sistema '$nome' cadastrado com sucesso!";
            } else {
                $mensagemErro = "Preencha o nome do sistema.";
            }
        } elseif ($action === 'update_sistema') {
            $idSistema = (int)$_POST['idSistema'];
            $nome      = trim($_POST['nome']);
            $descricao = trim($_POST['descricao']);
            $ativo     = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;
            if ($idSistema > 0 && $nome !== '') {
                $sysTable = $getRealTable('sistema', 'sistemas');

                $colsSistema = [];
                try {
                    $st = $pdo->query("SHOW COLUMNS FROM `$sysTable`");
                    if ($st) $colsSistema = $st->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Exception $e) {}

                if (!in_array('descricao', $colsSistema)) {
                    try {
                        $pdo->exec("ALTER TABLE `$sysTable` ADD COLUMN descricao VARCHAR(255) NULL");
                        $colsSistema[] = 'descricao';
                    } catch (\Exception $e) {}
                }
                if (!in_array('ativo', $colsSistema)) {
                    try {
                        $pdo->exec("ALTER TABLE `$sysTable` ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
                        $colsSistema[] = 'ativo';
                    } catch (\Exception $e) {}
                }

                $idCol   = in_array('idSistema', $colsSistema) ? 'idSistema' : (in_array('id', $colsSistema) ? 'id' : (in_array('id_sistema', $colsSistema) ? 'id_sistema' : (!empty($colsSistema[0]) ? $colsSistema[0] : 'idSistema')));
                $nameCol = in_array('nomeSistema', $colsSistema) ? 'nomeSistema' : (in_array('nomSistema', $colsSistema) ? 'nomSistema' : (in_array('nome', $colsSistema) ? 'nome' : (in_array('sistema', $colsSistema) ? 'sistema' : (!empty($colsSistema[1]) ? $colsSistema[1] : 'nomeSistema'))));
                $hasDesc = in_array('descricao', $colsSistema);

                if ($hasDesc) {
                    $stmt = $pdo->prepare("UPDATE `$sysTable` SET `$nameCol` = :nome, `descricao` = :descricao, `ativo` = :ativo WHERE `$idCol` = :id");
                    $stmt->execute([':nome' => $nome, ':descricao' => $descricao, ':ativo' => $ativo, ':id' => $idSistema]);
                } else {
                    $stmt = $pdo->prepare("UPDATE `$sysTable` SET `$nameCol` = :nome, `ativo` = :ativo WHERE `$idCol` = :id");
                    $stmt->execute([':nome' => $nome, ':ativo' => $ativo, ':id' => $idSistema]);
                }
                $mensagemSucesso = "Sistema ID #$idSistema atualizado com sucesso!";
            }
        } elseif ($action === 'delete_sistema') {
            $idSistema = (int)$_POST['idSistema'];
            if ($idSistema > 0) {
                $sysTable = $getRealTable('sistema', 'sistemas');

                $colsSistema = [];
                try {
                    $st = $pdo->query("SHOW COLUMNS FROM `$sysTable`");
                    if ($st) $colsSistema = $st->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Exception $e) {}

                $idCol = in_array('idSistema', $colsSistema) ? 'idSistema' : (in_array('id', $colsSistema) ? 'id' : (in_array('id_sistema', $colsSistema) ? 'id_sistema' : (!empty($colsSistema[0]) ? $colsSistema[0] : 'idSistema')));

                $stmt = $pdo->prepare("DELETE FROM `$sysTable` WHERE `$idCol` = :id");
                $stmt->execute([':id' => $idSistema]);
                $mensagemSucesso = "Sistema ID #$idSistema removido com sucesso!";
            }
        }
    } catch (Exception $e) {
        $mensagemErro = "Erro ao executar ação: " . $e->getMessage();
    }
}

// ==========================================
// CONSULTA DE DADOS (PROTEÇÃO SQLSTATE 42S22)
// ==========================================
$safeFetchAll = function($table, $preferredIdCol) use ($pdo) {
    try {
        return $pdo->query("SELECT * FROM `$table` ORDER BY `$preferredIdCol` ASC")->fetchAll();
    } catch (\PDOException $e) {
        try {
            return $pdo->query("SELECT * FROM `$table` ORDER BY 1 ASC")->fetchAll();
        } catch (\Exception $ex) {
            return [];
        }
    } catch (\Exception $e) {
        return [];
    }
};

$sysTable   = $getRealTable('sistema', 'sistemas');
$empTable   = $getRealTable('empresa', 'empresas');
$veicTable  = $getRealTable('veiculo', 'veiculos');
$linhaTable = $getRealTable('linha', 'linhas');

$linhas     = $safeFetchAll($linhaTable, 'idLinha');
$locais     = $safeFetchAll('cb_locais', 'idLocal');
$usuarios   = $safeFetchAll('cb_usuarios', 'idusuarios');
$veiculos   = $safeFetchAll($veicTable, 'idVeiculo');
$empresas   = $safeFetchAll($empTable, 'idEmpresa');
$sistemas   = $safeFetchAll($sysTable, 'idSistema');

$countLinhas     = count($linhas);
$countLocais     = count($locais);
$countUsuarios   = count($usuarios);
$countVeiculos   = count($veiculos);
$countEmpresas   = count($empresas);
$countSistemas   = count($sistemas);

// Criar mapa idSistema => nome para rápida associação na tabela de empresas
$sistemasMap = [];
foreach ($sistemas as $s) {
    $sId = isset($s['idSistema']) ? $s['idSistema'] : (isset($s['id']) ? $s['id'] : (isset($s['id_sistema']) ? $s['id_sistema'] : reset($s)));
    $sNome = isset($s['nomeSistema']) ? $s['nomeSistema'] : (isset($s['nomSistema']) ? $s['nomSistema'] : (isset($s['nome']) ? $s['nome'] : (isset($s['sistema']) ? $s['sistema'] : 'Sistema #' . $sId)));
    $sistemasMap[$sId] = $sNome;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>contaBuzu — Painel Administrativo</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* Estilos do Popup de Filtro (Idênticos ao mobiApps) */
        .dropdown-menu-wrapper {
            position: relative !important;
            display: inline-block !important;
            user-select: none !important;
            -webkit-user-select: none !important;
        }

        .dropdown-menu-card {
            display: none !important;
            flex-direction: column !important;
            position: absolute !important;
            top: 100% !important;
            right: 0 !important;
            margin-top: 6px !important;
            background: #ffffff !important;
            border: 1px solid #cbd5e1 !important;
            border-radius: 8px !important;
            box-shadow: 0 10px 25px -3px rgba(0, 0, 0, 0.08), 0 4px 6px -4px rgba(0, 0, 0, 0.05) !important;
            min-width: 180px !important;
            z-index: 1000 !important;
            overflow: hidden !important;
            padding: 0 !important;
            animation: fadeIn 0.15s ease-out !important;
        }

        .dropdown-menu-card.show {
            display: flex !important;
        }

        .dropdown-item {
            display: flex !important;
            align-items: center !important;
            justify-content: space-between !important;
            width: 100% !important;
            padding: 12px 16px !important;
            font-size: 0.95rem !important;
            font-weight: 500 !important;
            color: #1e293b !important;
            background: transparent !important;
            border: none !important;
            text-align: left !important;
            cursor: pointer !important;
            transition: background 0.15s ease, color 0.15s ease !important;
        }

        .dropdown-item:hover {
            background-color: #f8fafc !important;
        }

        .dropdown-item.selected {
            font-weight: 700 !important;
            color: #0f172a !important;
            background-color: #f0f4fe !important;
        }

        .dropdown-item .check-icon {
            display: none !important;
            color: #0f172a !important;
            margin-left: 12px !important;
        }

        .dropdown-item.selected .check-icon {
            display: block !important;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-4px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Restauração do Design Moderno SaaS do Painel Administrativo */
        body.admin-body {
            background-color: #f8fafc !important;
            background-image: none !important;
            color: #1e293b !important;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif !important;
        }

        body.admin-body *, 
        body.admin-body input, 
        body.admin-body select, 
        body.admin-body button, 
        body.admin-body table, 
        body.admin-body th, 
        body.admin-body td {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif !important;
        }

        body.admin-body .dashboard-container {
            max-width: 1400px !important;
            margin: 20px auto !important;
            padding: 0 16px !important;
        }

        body.admin-body .dashboard-card {
            background: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 16px !important;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.03) !important;
            overflow: hidden !important;
        }

        body.admin-body .dashboard-header {
            background: #ffffff !important;
            border-bottom: 1px solid #e2e8f0 !important;
            padding: 20px 40px !important;
            margin-bottom: 32px !important;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.03) !important;
            color: #0f172a !important;
        }

        body.admin-body .dashboard-header h2 {
            font-size: 1.25rem !important;
            font-weight: 700 !important;
            color: #0f172a !important;
            letter-spacing: normal !important;
            text-transform: none !important;
        }

        body.admin-body .dashboard-header .user-avatar {
            width: 50px !important;
            height: 50px !important;
            border-radius: 14px !important;
            background: linear-gradient(135deg, #003B7A 0%, #0054A6 100%) !important;
            color: white !important;
            border: none !important;
            box-shadow: 0 4px 12px rgba(0, 84, 166, 0.25) !important;
        }

        body.admin-body .tabs-navigation {
            display: flex !important;
            gap: 8px !important;
            border-bottom: 2px solid #e2e8f0 !important;
            margin-bottom: 20px !important;
            margin-top: 10px !important;
            background: transparent !important;
            padding: 0 !important;
        }

        body.admin-body .tab-btn {
            background: transparent !important;
            border: none !important;
            border-bottom: 3px solid transparent !important;
            border-radius: 0 !important;
            padding: 12px 24px !important;
            font-size: 0.95rem !important;
            font-weight: 600 !important;
            color: #64748b !important;
            cursor: pointer !important;
            text-transform: none !important;
            letter-spacing: normal !important;
            box-shadow: none !important;
            margin-bottom: -2px !important;
        }

        body.admin-body .tab-btn:hover {
            color: #0054A6 !important;
            background: rgba(226, 232, 240, 0.4) !important;
        }

        body.admin-body .tab-btn.active {
            color: #0054A6 !important;
            border-bottom-color: #0054A6 !important;
            border-top: none !important;
            background: #ffffff !important;
            box-shadow: none !important;
            font-weight: 700 !important;
        }

        body.admin-body .tab-badge {
            background: #eff6ff !important;
            color: #0054A6 !important;
            border: 1px solid #bfdbfe !important;
            font-size: 0.8rem !important;
            padding: 2px 8px !important;
            border-radius: 20px !important;
            font-weight: 700 !important;
        }

        body.admin-body table.apps-table,
        body.admin-body table {
            border: none !important;
            width: 100% !important;
            border-collapse: collapse !important;
        }

        body.admin-body table th {
            background: #f8fafc !important;
            color: #64748b !important;
            font-size: 0.78rem !important;
            font-weight: 700 !important;
            text-transform: uppercase !important;
            letter-spacing: 0.05em !important;
            border-bottom: 2px solid #cbd5e1 !important;
            border-top: none !important;
            border-left: none !important;
            border-right: 1px solid #cbd5e1 !important;
        }

        body.admin-body table th:last-child {
            border-right: none !important;
        }

        body.admin-body table td {
            border-bottom: 1px solid #e2e8f0 !important;
            border-top: none !important;
            border-left: none !important;
            border-right: 1px solid #e2e8f0 !important;
        }

        body.admin-body table td:last-child {
            border-right: none !important;
        }

        body.admin-body .badge-status-ativo {
            background-color: #dcfce7 !important;
            color: #15803d !important;
            padding: 4px 10px !important;
            border-radius: 20px !important;
            font-size: 0.78rem !important;
            font-weight: 700 !important;
            border: none !important;
        }

        body.admin-body .badge-status-inativo {
            background-color: #fee2e2 !important;
            color: #b91c1c !important;
            padding: 4px 10px !important;
            border-radius: 20px !important;
            font-size: 0.78rem !important;
            font-weight: 700 !important;
            border: none !important;
        }

        body.admin-body .btn-add-action {
            background: linear-gradient(135deg, #003B7A 0%, #0054A6 100%) !important;
            color: #ffffff !important;
            border: none !important;
            border-radius: 10px !important;
            padding: 10px 18px !important;
            font-weight: 600 !important;
            font-size: 0.9rem !important;
            box-shadow: 0 4px 12px rgba(0, 84, 166, 0.25) !important;
            cursor: pointer !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            text-transform: none !important;
            letter-spacing: normal !important;
        }

        body.admin-body .btn-add-action:hover {
            background: linear-gradient(135deg, #002D5E 0%, #004385 100%) !important;
            transform: translateY(-1px) !important;
        }

        body.admin-body .btn-import-action {
            background: #ffffff !important;
            color: #0054A6 !important;
            border: 1.5px solid #0054A6 !important;
            border-radius: 10px !important;
            padding: 9px 16px !important;
            font-weight: 600 !important;
            font-size: 0.9rem !important;
            cursor: pointer !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            text-transform: none !important;
            letter-spacing: normal !important;
            transition: all 0.2s ease !important;
        }

        body.admin-body .btn-import-action:hover {
            background: #f0f7ff !important;
            border-color: #003B7A !important;
            color: #003B7A !important;
            transform: translateY(-1px) !important;
            box-shadow: 0 4px 10px rgba(0, 84, 166, 0.12) !important;
        }

        @media (max-width: 768px) {
            body.admin-body .dashboard-header {
                padding: 14px 16px !important;
                margin-bottom: 16px !important;
                flex-direction: row !important;
                align-items: center !important;
                justify-content: space-between !important;
            }
            body.admin-body .dashboard-header .user-avatar {
                width: 40px !important;
                height: 40px !important;
                border-radius: 10px !important;
            }
            body.admin-body .dashboard-header h2 {
                font-size: 1.05rem !important;
            }
            body.admin-body .tabs-navigation {
                display: none !important;
            }
            body.admin-body .admin-toolbar {
                flex-direction: column !important;
                align-items: stretch !important;
            }
            body.admin-body .admin-toolbar > div {
                min-width: 0 !important;
                width: 100% !important;
            }
        }
    </style>
    <script>
        var activeTabId = '<?php echo htmlspecialchars($activeTab); ?>';
        var selectedStatusFilter = 'all';

        function switchTab(tabId, btn) {
            activeTabId = tabId;
            try {
                localStorage.setItem('contaBuzu_activeTab', tabId);
            } catch(e) {}

            var tabInputs = document.querySelectorAll('.input-active-tab');
            tabInputs.forEach(function(inp) {
                inp.value = tabId;
            });

            var contents = document.getElementsByClassName('tab-content');
            for (var i = 0; i < contents.length; i++) {
                contents[i].style.display = 'none';
            }
            var targetContent = document.getElementById(tabId);
            if (targetContent) targetContent.style.display = 'block';

            var buttons = document.getElementsByClassName('tab-btn');
            for (var i = 0; i < buttons.length; i++) {
                buttons[i].classList.remove('active');
            }
            if (btn) {
                btn.classList.add('active');
            } else {
                var targetBtn = document.querySelector(".tab-btn[onclick*='" + tabId + "']");
                if (targetBtn) targetBtn.classList.add('active');
            }

            var userFilterContainer = document.getElementById('user-status-filter-container');
            var dropdown = document.getElementById('status-dropdown');
            var filterableTabs = ['tab-linhas', 'tab-usuarios', 'tab-veiculos', 'tab-sistemas'];
            if (userFilterContainer) {
                userFilterContainer.style.display = (filterableTabs.indexOf(tabId) !== -1) ? 'inline-block' : 'none';
            }
            if (filterableTabs.indexOf(tabId) === -1 && dropdown) {
                dropdown.classList.remove('show');
            }

            var searchInput = document.getElementById('search-input');
            if (searchInput) handleSearch(searchInput.value);

            var adminTabLabels = {
                'tab-linhas': 'Linhas',
                'tab-locais': 'Locais',
                'tab-usuarios': 'Usuários',
                'tab-veiculos': 'Veículos',
                'tab-empresas': 'Empresas',
                'tab-sistemas': 'Sistemas'
            };
            var pillName = document.getElementById('cb-admin-current-tab-name');
            if (pillName && adminTabLabels[tabId]) {
                pillName.textContent = adminTabLabels[tabId];
            }
            var drawerItems = document.querySelectorAll('.cb-drawer-nav-item[data-admin-tab]');
            drawerItems.forEach(function(item) {
                item.classList.toggle('active', item.getAttribute('data-admin-tab') === tabId);
            });
            closeAdminMobileDrawer();
        }

        function toggleAdminMobileDrawer() {
            var drawer = document.getElementById('cb-admin-mobile-drawer');
            var backdrop = document.getElementById('cb-admin-mobile-backdrop');
            var trigger = document.getElementById('cb-admin-hamburger-trigger');
            if (!drawer || !backdrop) return;
            var isOpen = drawer.classList.toggle('open');
            backdrop.classList.toggle('open', isOpen);
            if (trigger) trigger.classList.toggle('is-active', isOpen);
            document.body.style.overflow = isOpen ? 'hidden' : '';
        }

        function closeAdminMobileDrawer() {
            var drawer = document.getElementById('cb-admin-mobile-drawer');
            var backdrop = document.getElementById('cb-admin-mobile-backdrop');
            var trigger = document.getElementById('cb-admin-hamburger-trigger');
            if (drawer) drawer.classList.remove('open');
            if (backdrop) backdrop.classList.remove('open');
            if (trigger) trigger.classList.remove('is-active');
            document.body.style.overflow = '';
        }

        document.addEventListener("DOMContentLoaded", function() {
            var isPost = <?php echo ($_SERVER['REQUEST_METHOD'] === 'POST') ? 'true' : 'false'; ?>;
            var currentTab = '<?php echo htmlspecialchars($activeTab); ?>';

            if (!isPost) {
                try {
                    var savedTab = localStorage.getItem('contaBuzu_activeTab');
                    if (savedTab && document.getElementById(savedTab)) {
                        currentTab = savedTab;
                    }
                } catch(e) {}
            }

            var targetBtn = document.querySelector(".tab-btn[onclick*='" + currentTab + "']");
            if (targetBtn) {
                switchTab(currentTab, targetBtn);
            } else {
                switchTab(currentTab, null);
            }
        });

        // Abrir/fechar menu dropdown do filtro de status (copiado de mobiApps)
        function toggleFilterDropdown(event) {
            if (event) event.stopPropagation();
            var dropdown = document.getElementById('status-dropdown');
            if (dropdown) {
                dropdown.classList.toggle('show');
            }
        }

        // Selecionar o filtro de status (copiado de mobiApps)
        function selectStatusFilter(val, label, element, event) {
            if (event) event.stopPropagation();
            selectedStatusFilter = val;

            var items = document.querySelectorAll('#status-dropdown .dropdown-item');
            items.forEach(function(item) {
                item.classList.remove('selected');
            });

            if (element) {
                element.classList.add('selected');
            }

            var dropdown = document.getElementById('status-dropdown');
            if (dropdown) {
                dropdown.classList.remove('show');
            }

            var searchInput = document.getElementById('search-input');
            handleSearch(searchInput ? searchInput.value : '');
        }

        // Fechar dropdown ao clicar fora (copiado de mobiApps)
        window.addEventListener('click', function(e) {
            var dropdown = document.getElementById('status-dropdown');
            var button = document.getElementById('status-filter-trigger');
            if (dropdown && button && !button.contains(e.target) && !dropdown.contains(e.target)) {
                dropdown.classList.remove('show');
            }
        });

        // Salvar HTML original das células para termo destacado e aplicar filtro inicial
        document.addEventListener("DOMContentLoaded", function() {
            // Ocultar mensagens de alerta (sucesso/erro) automaticamente após 2 segundos
            var alerts = document.querySelectorAll('.alert');
            alerts.forEach(function(alertEl) {
                setTimeout(function() {
                    alertEl.classList.add('fade-out');
                    setTimeout(function() {
                        alertEl.style.display = 'none';
                    }, 500);
                }, 2000);
            });

            var cells = document.querySelectorAll(".apps-table tbody td");
            cells.forEach(function(cell) {
                if (cell.querySelector('button') || cell.querySelector('form') || cell.querySelector('a')) return;
                cell.setAttribute("data-original", cell.innerHTML);
            });

            // Aplica o filtro inicial se a aba de usuários estiver visível
            var searchInput = document.getElementById('search-input');
            handleSearch(searchInput ? searchInput.value : '');

            // Máscara dinâmica para o formato AAA - 9X99 no cadastro de veículo
            var inputPlacaVeic = document.getElementById('veiculo-placa');
            if (inputPlacaVeic) {
                inputPlacaVeic.addEventListener('input', function() {
                    var raw = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
                    var formatted = '';
                    for (var i = 0; i < raw.length && i < 7; i++) {
                        var ch = raw[i];
                        if (i < 3) {
                            if (/[A-Z]/.test(ch)) formatted += ch;
                        } else if (i === 3) {
                            if (/[0-9]/.test(ch)) formatted += ' - ' + ch;
                        } else if (i === 4) {
                            if (/[A-Z0-9]/.test(ch)) formatted += ch;
                        } else {
                            if (/[0-9]/.test(ch)) formatted += ch;
                        }
                    }
                    this.value = formatted;
                });
            }
        });


        // Pesquisa instantânea na aba ativa com filtro de status de usuário e destaque de termo
        function handleSearch(query) {
            query = (query || "").trim().toLowerCase();
            var activeTab = document.getElementById(activeTabId);
            if (!activeTab) return;

            var selectedStatus = selectedStatusFilter;

            var rows = activeTab.querySelectorAll("tbody tr");
            rows.forEach(function(row) {
                if (row.cells.length === 1) return;

                // Nas abas aplicáveis, aplica o filtro de status (Ativos, Inativos ou Todos)
                var filterableTabs = ['tab-linhas', 'tab-usuarios', 'tab-veiculos', 'tab-sistemas'];
                if (filterableTabs.indexOf(activeTabId) !== -1) {
                    var rowStatus = row.getAttribute('data-status');
                    if (rowStatus && selectedStatus !== 'all' && rowStatus !== selectedStatus) {
                        row.style.display = 'none';
                        return;
                    }
                }

                var matches = false;
                var cells = row.querySelectorAll("td");

                cells.forEach(function(cell) {
                    var original = cell.getAttribute("data-original");
                    if (!original) {
                        if (cell.textContent.toLowerCase().indexOf(query) !== -1) matches = true;
                        return;
                    }

                    if (query === "") {
                        cell.innerHTML = original;
                    } else {
                        var tempDiv = document.createElement("div");
                        tempDiv.innerHTML = original;
                        var text = tempDiv.textContent || tempDiv.innerText;

                        if (text.toLowerCase().indexOf(query) !== -1) {
                            matches = true;
                            var regex = new RegExp("(" + escapeRegExp(query) + ")", "gi");
                            cell.innerHTML = text.replace(regex, '<mark class="search-highlight">$1</mark>');
                        } else {
                            cell.innerHTML = original;
                        }
                    }
                });

                row.style.display = matches || query === "" ? "" : "none";
            });
        }

        function escapeRegExp(string) {
            return string.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }

        // Controle dos Modais
        function openModal(id) {
            document.getElementById(id).style.display = 'flex';
        }

        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
        }

        function openNewModalForActiveTab() {
            if (activeTabId === 'tab-linhas') {
                document.getElementById('linha-action').value = 'create_linha';
                document.getElementById('linha-id').value = '';
                document.getElementById('linha-numero').value = '';
                document.getElementById('linha-descricao').value = '';
                document.getElementById('linha-ativo').value = '1';
                document.getElementById('modal-linha-title').innerText = 'Nova Linha';
                openModal('modal-linha');
            } else if (activeTabId === 'tab-locais') {
                document.getElementById('local-action').value = 'create_local';
                document.getElementById('local-id').value = '';
                document.getElementById('local-input').value = '';
                document.getElementById('regiao-input').value = '';
                document.getElementById('local-ativo').value = '1';
                document.getElementById('modal-local-title').innerText = 'Novo Local';
                openModal('modal-local');
            } else if (activeTabId === 'tab-usuarios') {
                document.getElementById('usuario-action').value = 'create_usuario';
                document.getElementById('usuario-id').value = '';
                document.getElementById('usuario-nome').value = '';
                document.getElementById('usuario-login').value = '';
                document.getElementById('usuario-email').value = '';
                document.getElementById('usuario-senha').value = '';
                document.getElementById('usuario-senha').required = true;
                document.getElementById('senha-help').style.display = 'none';
                document.getElementById('usuario-acesso').value = '0';
                document.getElementById('usuario-ativo').value = '1';
                document.getElementById('modal-usuario-title').innerText = 'Novo Usuário';
                openModal('modal-usuario');
            } else if (activeTabId === 'tab-veiculos') {
                document.getElementById('veiculo-action').value = 'create_veiculo';
                document.getElementById('veiculo-id').value = '';
                document.getElementById('veiculo-prefixo').value = '';
                document.getElementById('veiculo-placa').value = '';
                document.getElementById('veiculo-capacidade').value = '';
                document.getElementById('veiculo-ativo').value = '1';
                document.getElementById('modal-veiculo-title').innerText = 'Novo Veículo';
                openModal('modal-veiculo');
            } else if (activeTabId === 'tab-empresas') {
                document.getElementById('empresa-action').value = 'create_empresa';
                document.getElementById('empresa-id').value = '';
                document.getElementById('empresa-nome').value = '';
                document.getElementById('modal-empresa-title').innerText = 'Nova Empresa';
                openModal('modal-empresa');
            } else if (activeTabId === 'tab-sistemas') {
                document.getElementById('sistema-action').value = 'create_sistema';
                document.getElementById('sistema-id').value = '';
                document.getElementById('sistema-nome').value = '';
                document.getElementById('sistema-descricao').value = '';
                document.getElementById('sistema-ativo').value = '1';
                document.getElementById('modal-sistema-title').innerText = 'Novo Sistema';
                openModal('modal-sistema');
            }
        }

        function formatLinhaNumeroInput(el) {
            var v = el.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
            if (v.length > 6) v = v.substring(0, 6);
            if (v.length > 4) {
                el.value = v.substring(0, 4) + '-' + v.substring(4);
            } else {
                el.value = v;
            }
        }

        function formatLinhaDescricaoInput(el) {
            el.value = el.value.toUpperCase();
        }

        function editLinha(data) {
            document.getElementById('linha-action').value = 'update_linha';
            document.getElementById('linha-id').value = data.idLinha || data.idlinha || data.id || data.id_linha || '';
            document.getElementById('linha-numero').value = data.numero || '';
            document.getElementById('linha-descricao').value = data.descricao || data.linha || '';
            var ativoVal = (data.ativo !== undefined && data.ativo !== null && data.ativo !== '') ? String(data.ativo) : '1';
            document.getElementById('linha-ativo').value = ativoVal;
            document.getElementById('modal-linha-title').innerText = 'Editar Linha';
            openModal('modal-linha');
        }

        function editLocal(data) {
            document.getElementById('local-action').value = 'update_local';
            document.getElementById('local-id').value = data.idLocal || data.idlocal || data.id || data.id_local || '';
            document.getElementById('local-input').value = data.local || '';
            document.getElementById('regiao-input').value = data.regiao || '';
            var ativoVal = (data.ativo !== undefined && data.ativo !== null && data.ativo !== '') ? String(data.ativo) : '1';
            document.getElementById('local-ativo').value = ativoVal;
            document.getElementById('modal-local-title').innerText = 'Editar Local';
            openModal('modal-local');
        }

        function editUsuario(data) {
            document.getElementById('usuario-action').value = 'update_usuario';
            document.getElementById('usuario-id').value = data.idusuarios || data.idusuario || data.id || data.id_usuario || '';
            document.getElementById('usuario-nome').value = data.nome || '';
            document.getElementById('usuario-login').value = data.login || '';
            document.getElementById('usuario-email').value = data.email || '';
            document.getElementById('usuario-senha').value = '';
            document.getElementById('usuario-senha').required = false;
            document.getElementById('senha-help').style.display = 'inline';
            document.getElementById('usuario-acesso').value = data.acesso !== undefined ? data.acesso : 0;
            var ativoVal = (data.ativo !== undefined && data.ativo !== null && data.ativo !== '') ? String(data.ativo) : '1';
            document.getElementById('usuario-ativo').value = ativoVal;
            document.getElementById('modal-usuario-title').innerText = 'Editar Usuário';
            openModal('modal-usuario');
        }

        function editVeiculo(data) {
            document.getElementById('veiculo-action').value = 'update_veiculo';
            document.getElementById('veiculo-id').value = data.idVeiculo || data.idveiculo || data.id || data.id_veiculo || '';
            document.getElementById('veiculo-prefixo').value = data.prefixo !== undefined ? data.prefixo : '';
            document.getElementById('veiculo-placa').value = (data.placa && data.placa !== '0') ? data.placa : (data.prefixo || '');
            document.getElementById('veiculo-capacidade').value = (data.capacidade !== undefined && data.capacidade !== null && Number(data.capacidade) > 0) ? String(data.capacidade) : '';
            var ativoVal = (data.ativo !== undefined && data.ativo !== null && data.ativo !== '') ? String(data.ativo) : '1';
            document.getElementById('veiculo-ativo').value = ativoVal;
            document.getElementById('modal-veiculo-title').innerText = 'Editar Veículo';
            openModal('modal-veiculo');
        }

        function editEmpresa(data) {
            document.getElementById('empresa-action').value = 'update_empresa';
            document.getElementById('empresa-id').value = data.idEmpresa || data.idempresa || data.id || data.id_empresa || '';
            document.getElementById('empresa-nome').value = data.nome || data.empresa || '';
            var sysSelect = document.getElementById('empresa-idsistema');
            if (sysSelect) sysSelect.value = data.idSistema || data.idsistemas || data.id_sistema || '';
            document.getElementById('modal-empresa-title').innerText = 'Editar Empresa';
            openModal('modal-empresa');
        }

        function editSistema(data) {
            document.getElementById('sistema-action').value = 'update_sistema';
            document.getElementById('sistema-id').value = data.idSistema || data.idsistemas || data.id || data.id_sistema || data.idsistema || '';
            document.getElementById('sistema-nome').value = data.nomeSistema || data.nomSistema || data.nome || data.sistema || '';
            document.getElementById('sistema-descricao').value = data.descricao || '';
            var ativoVal = (data.ativo !== undefined && data.ativo !== null && data.ativo !== '') ? String(data.ativo) : '1';
            document.getElementById('sistema-ativo').value = ativoVal;
            document.getElementById('modal-sistema-title').innerText = 'Editar Sistema';
            openModal('modal-sistema');
        }

        // ==========================================
        // CARREGAMENTO DE DADOS VIA CSV
        // ==========================================
        var currentImportType = 'linhas';

        function openImportCsvModal(type) {
            currentImportType = type;
            var fileInput = document.getElementById('import-csv-file');
            if (fileInput) fileInput.value = '';
            var delimSelect = document.getElementById('import-csv-delimiter');
            if (delimSelect) delimSelect.value = 'auto';

            if (type === 'linhas') {
                document.getElementById('import-csv-action').value = 'import_csv_linhas';
                document.getElementById('import-csv-active-tab').value = 'tab-linhas';
                document.getElementById('modal-import-csv-title').innerText = 'Carregar Linhas via CSV';
                document.getElementById('import-csv-instructions').innerHTML = 
                    '<div style="font-weight: 700; color: #0f172a; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16" style="color: #0054A6;"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z" /></svg>' +
                    'Estrutura Esperada do Arquivo CSV:</div>' +
                    '<ul style="margin: 0; padding-left: 18px; line-height: 1.6;">' +
                    '<li><strong>Colunas recomendadas:</strong> <code>numero</code> e <code>descricao</code> (opcional: <code>ativo</code>).</li>' +
                    '<li><strong>Formato do número:</strong> <code>XXXX-XX</code> (ex: <code>0101-00</code>).</li>' +
                    '<li><strong>Sem coluna de ID:</strong> Não envie ID (o banco adiciona o autoincrement automaticamente; caso presente, ele é descartado).</li>' +
                    '<li><strong>Tratamento de duplicados:</strong> Números de linha já cadastrados ou repetidos no arquivo serão <strong>ignorados automaticamente</strong>, cadastrando normalmente todo o restante.</li>' +
                    '</ul>';
            } else {
                document.getElementById('import-csv-action').value = 'import_csv_veiculos';
                document.getElementById('import-csv-active-tab').value = 'tab-veiculos';
                document.getElementById('modal-import-csv-title').innerText = 'Carregar Veículos via CSV';
                document.getElementById('import-csv-instructions').innerHTML = 
                    '<div style="font-weight: 700; color: #0f172a; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16" style="color: #0054A6;"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z" /></svg>' +
                    'Estrutura Esperada do Arquivo CSV:</div>' +
                    '<ul style="margin: 0; padding-left: 18px; line-height: 1.6;">' +
                    '<li><strong>Colunas recomendadas:</strong> <code>placa</code> e <code>prefixo</code> (opcional: <code>ativo</code>).</li>' +
                    '<li><strong>Formato da placa:</strong> <code>AAA - 9X99</code> ou <code>AAA9X99</code> (padrão Mercosul ou cinza, ex: <code>ABC - 1234</code> ou <code>ABC - 1D23</code>).</li>' +
                    '<li><strong>Sem coluna de ID:</strong> Não envie ID (o banco adiciona o autoincrement automaticamente; caso presente, ele é descartado).</li>' +
                    '<li><strong>Tratamento de duplicados:</strong> Veículos com placas já cadastradas ou repetidas no arquivo serão <strong>ignorados automaticamente</strong>, cadastrando normalmente todo o restante.</li>' +
                    '</ul>';
            }
            openModal('modal-import-csv');
        }

        function promptConfirmImportCsv() {
            var fileInput = document.getElementById('import-csv-file');
            if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
                alert('Por favor, selecione um arquivo CSV para continuar.');
                return;
            }
            var file = fileInput.files[0];
            var delimSelect = document.getElementById('import-csv-delimiter');
            var delimText = delimSelect ? delimSelect.options[delimSelect.selectedIndex].text : 'Automático';
            var tipoStr = (currentImportType === 'linhas') ? 'Linhas' : 'Veículos';
            var campoDup = (currentImportType === 'linhas') ? 'número da linha' : 'placa do veículo';

            var sizeKb = Math.max(1, Math.round(file.size / 1024));
            var confirmMsg = 'Você está prestes a carregar os dados de <strong>' + escapeHtml(file.name) + '</strong> (' + sizeKb + ' KB) para a base de <strong>' + tipoStr + '</strong>.<br><br>' +
                '• <strong>Separador:</strong> ' + escapeHtml(delimText) + '<br>' +
                '• <strong>ID:</strong> O banco gerará os identificadores autoincrement automaticamente.<br>' +
                '• <strong>Duplicidades:</strong> Registros já existentes por <em>' + campoDup + '</em> serão descartados sem interromper o restante dos dados.<br><br>' +
                '<span style="color: #003B7A; font-weight: 600;">Deseja confirmar e iniciar a importação agora?</span>';

            document.getElementById('confirm-import-text').innerHTML = confirmMsg;
            openModal('modal-confirm-import');
        }

        function executeImportCsvSubmit() {
            closeModal('modal-confirm-import');
            closeModal('modal-import-csv');
            var form = document.getElementById('form-import-csv');
            if (form) form.submit();
        }

        function downloadTemplateCsv() {
            var csvContent = '';
            var fileName = '';
            if (currentImportType === 'linhas') {
                csvContent = "numero;descricao;ativo\r\n" +
                             "0101-00;LAPA X GRAÇA;1\r\n" +
                             "0202-00;BARRA X PITUBA;1\r\n" +
                             "0303-00;CENTRO X ESTAÇÃO DA LAPA;1\r\n";
                fileName = 'modelo_linhas_contaBuzu.csv';
            } else {
                csvContent = "placa;prefixo;ativo\r\n" +
                             "ABC - 1234;1001;1\r\n" +
                             "XYZ - 9D88;1002;1\r\n" +
                             "KJH - 4567;1003;1\r\n";
                fileName = 'modelo_veiculos_contaBuzu.csv';
            }
            var blob = new Blob(["\uFEFF" + csvContent], { type: 'text/csv;charset=utf-8;' });
            var link = document.createElement("a");
            var url = URL.createObjectURL(blob);
            link.setAttribute("href", url);
            link.setAttribute("download", fileName);
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            setTimeout(function() { URL.revokeObjectURL(url); }, 500);
        }

        function escapeHtml(text) {
            var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
            return (text || '').replace(/[&<>"']/g, function(m) { return map[m]; });
        }
    </script>
</head>
<body class="admin-body" style="background-color: #f8fafc; color: #1e293b;">

    <div class="dashboard-container">
        <div class="dashboard-card">

            <!-- Header do Painel mobiApps estilo SaaS -->
            <div class="dashboard-header" style="background: #ffffff; border-bottom: 1px solid #e2e8f0; padding: 20px 40px; margin-bottom: 32px; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.03);">
                <div class="dashboard-user">
                    <div class="user-avatar" style="width: 50px; height: 50px; border-radius: 14px; background: linear-gradient(135deg, #003B7A 0%, #0054A6 100%); color: white; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.1rem; box-shadow: 0 4px 12px rgba(0, 84, 166, 0.25);">
                        <?php echo htmlspecialchars($initials); ?>
                    </div>
                    <div class="user-info">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <h2 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin: 0;"><?php echo htmlspecialchars($loggedNome); ?></h2>
                            <span class="badge-admin">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="12" height="12">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12c0 1.268-.63 2.39-1.593 3.068a3.745 3.745 0 0 1-1.043 3.296 3.745 3.745 0 0 1-3.296 1.043A3.745 3.745 0 0 1 12 21c-1.268 0-2.39-.63-3.068-1.593a3.746 3.746 0 0 1-3.296-1.043 3.746 3.746 0 0 1-1.043-3.296A3.745 3.745 0 0 1 3 12c0-1.268.63-2.39 1.593-3.068a3.745 3.745 0 0 1 1.043-3.296 3.746 3.746 0 0 1 3.296-1.043A3.746 3.746 0 0 1 12 3c1.268 0 2.39.63 3.068 1.593a3.746 3.746 0 0 1 3.296 1.043 3.746 3.746 0 0 1 1.043 3.296A3.745 3.745 0 0 1 21 12Z" />
                                </svg>
                                Administrador
                            </span>
                        </div>
                        <p style="color: #64748b; font-size: 0.88rem; margin-top: 2px;">@<?php echo htmlspecialchars($loggedLogin); ?> • Painel de Gestão contaBuzu</p>
                    </div>
                </div>

                <div class="header-right-actions" style="display: flex; gap: 12px; align-items: center;">
                    <!-- Botão Voltar para Início -->
                    <a href="index.php" class="btn-secondary-action" style="text-decoration: none; border: 1px solid #cbd5e1; display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; font-weight: 600; font-size: 0.9rem; transition: all 0.2s;">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 15 3 9m0 0 6-6M3 9h12a6 6 0 0 1 0 12h-3" />
                        </svg>
                        Voltar para Início
                    </a>

                    <!-- Botão Sair -->
                    <a href="logout.php" class="btn-logout" style="text-decoration: none;">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15M12 9l-3 3m0 0 3 3m-3-3h12.75" />
                        </svg>
                        Sair
                    </a>
                </div>

                <!-- Botão Menu Hamburguer Mobile no Admin (Oculto no Desktop) -->
                <div class="cb-mobile-header-controls cb-mobile-only">
                    <button type="button" class="cb-hamburger-btn" id="cb-admin-hamburger-trigger" onclick="toggleAdminMobileDrawer()" aria-label="Abrir Menu Administrativo">
                        <span class="cb-hamburger-line"></span>
                        <span class="cb-hamburger-line"></span>
                        <span class="cb-hamburger-line"></span>
                    </button>
                </div>
            </div>

            <!-- Título e Subtítulo Principal -->
            <div style="margin-bottom: 28px;">
                <h1 style="font-size: 1.75rem; font-weight: 800; color: #0f172a; margin-bottom: 6px; letter-spacing: -0.5px;">Painel Administrativo</h1>
                <p style="color: #64748b; font-size: 1rem;">Visão geral e gerenciamento completo dos registros de transporte e usuários no banco de dados contaBuzu.</p>
            </div>

            <!-- Abas de Navegação -->
            <div class="tabs-navigation" style="margin-top: 10px;">
                <button class="tab-btn active" onclick="switchTab('tab-linhas', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                    </svg>
                    Linhas <span class="tab-badge"><?php echo $countLinhas; ?></span>
                </button>
                <button class="tab-btn" onclick="switchTab('tab-locais', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0z" />
                    </svg>
                    Locais <span class="tab-badge"><?php echo $countLocais; ?></span>
                </button>
                <button class="tab-btn" onclick="switchTab('tab-usuarios', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6 0 3.375 3.375 0 0 1 6 0zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0z" />
                    </svg>
                    Usuários <span class="tab-badge"><?php echo $countUsuarios; ?></span>
                </button>
                <button class="tab-btn" onclick="switchTab('tab-veiculos', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm9 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM3.75 9h16.5m-16.5 0L5.25 4.5h13.5L20.25 9m-16.5 0v6.75A1.5 1.5 0 0 0 5.25 17.25h13.5a1.5 1.5 0 0 0 1.5-1.5V9" />
                    </svg>
                    Veículos <span class="tab-badge"><?php echo $countVeiculos; ?></span>
                </button>
                <button class="tab-btn" onclick="switchTab('tab-empresas', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 21h19.5m-18-18v18m10.5-18v18m6-13.5V21M6.75 6.75h.75m-.75 3h.75m-.75 3h.75m3-6h.75m-.75 3h.75m-.75 3h.75M6.75 21v-3a1.5 1.5 0 0 1 1.5-1.5h3a1.5 1.5 0 0 1 1.5 1.5v3" />
                    </svg>
                    Empresas <span class="tab-badge"><?php echo $countEmpresas; ?></span>
                </button>
                <button class="tab-btn" onclick="switchTab('tab-sistemas', this)">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.75 3.104v5.714a2.25 2.25 0 0 1-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 0 1 4.5 0m0 0v5.714c0 .597.237 1.17.659 1.591L19 14.5M9.75 3.104c.251.023.501.05.75.082m5.25-.082c.25.023.5.05.75.082m-7.5 0a24.238 24.238 0 0 0-4.5.57M19 14.5A2.25 2.25 0 0 1 21.25 16.75v1.5A2.25 2.25 0 0 1 19 20.5H5a2.25 2.25 0 0 1-2.225-2.25v-1.5A2.25 2.25 0 0 1 5 14.5m14 0H5" />
                    </svg>
                    Sistemas <span class="tab-badge"><?php echo $countSistemas; ?></span>
                </button>
            </div>

            <!-- Toolbar de Busca e Filtros -->
            <div class="admin-toolbar" style="display: flex; gap: 12px; align-items: center; margin-bottom: 24px;">
                <div style="position: relative; flex: 1; min-width: 280px;">
                    <div style="position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #64748b; display: flex; align-items: center; pointer-events: none;">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" width="20" height="20">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.602 10.602Z" />
                        </svg>
                    </div>
                    <input type="text" id="search-input" oninput="handleSearch(this.value)" placeholder="Pesquisar informação específica na aba ativa..." 
                           style="width: 100%; padding: 13px 16px 13px 48px; font-size: 0.95rem; border: 1px solid #cbd5e1; border-radius: 10px; outline: none; transition: all 0.2s ease; background: #ffffff;"
                           onfocus="this.style.borderColor='#0054A6'; this.style.boxShadow='0 0 0 4px rgba(0, 84, 166, 0.12)';"
                           onblur="this.style.borderColor='#cbd5e1'; this.style.boxShadow='none';"
                           autocomplete="off">
                </div>

                <!-- Filtro de Status (Copiado de mobiApps - Estilizado em Popover de Lupa/Funil) -->
                <div id="user-status-filter-container" class="dropdown-menu-wrapper" style="display: none;">
                    <!-- Botão de Gatilho do Filtro -->
                    <button type="button" id="status-filter-trigger" onclick="toggleFilterDropdown(event)"
                            title="Filtrar por Status"
                            style="display: flex; align-items: center; justify-content: center; width: 49px; padding: 0; border: 1px solid #cbd5e1; border-radius: 6px; outline: none; background-color: #ffffff; cursor: pointer; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05); height: 49px; transition: border-color 0.15s ease;"
                            onmouseover="this.style.borderColor='#0054A6';"
                            onmouseout="this.style.borderColor='#cbd5e1';">
                        <!-- Ícone de Filtro (Funil) -->
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="20" height="20" style="color: #64748b; pointer-events: none;">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3c2.755 0 5.455.232 8.083.678.533.09.917.556.917 1.096v1.044a2.25 2.25 0 0 1-.659 1.591l-5.432 5.432a2.25 2.25 0 0 0-.659 1.591v2.927a2.25 2.25 0 0 1-1.244 2.013L9.75 21v-6.568a2.25 2.25 0 0 0-.659-1.591L3.659 7.409A2.25 2.25 0 0 1 3 5.818V4.774c0-.54.384-1.006.917-1.096A48.32 48.32 0 0 1 12 3Z" />
                        </svg>
                    </button>

                    <!-- Menu Dropdown Popover (Identico à imagem enviada) -->
                    <div id="status-dropdown" class="dropdown-menu-card">
                        <button type="button" class="dropdown-item" onclick="selectStatusFilter('1', 'Ativos', this, event)">
                            <span>Somente Ativos</span>
                            <svg class="check-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="16" height="16">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                            </svg>
                        </button>
                        <button type="button" class="dropdown-item" onclick="selectStatusFilter('0', 'Inativos', this, event)">
                            <span>Somente Inativos</span>
                            <svg class="check-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="16" height="16">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                            </svg>
                        </button>
                        <button type="button" class="dropdown-item selected" onclick="selectStatusFilter('all', 'Todos', this, event)">
                            <span>Todos</span>
                            <svg class="check-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="16" height="16">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Mensagens Alerta -->
            <?php if ($mensagemSucesso): ?>
                <div class="alert alert-success" style="border-radius: 12px; margin-bottom: 24px; box-shadow: 0 4px 12px rgba(22, 163, 74, 0.1);">
                    <span>✓ <?php echo htmlspecialchars($mensagemSucesso); ?></span>
                    <button class="alert-close" onclick="this.parentElement.style.display='none'">&times;</button>
                </div>
            <?php endif; ?>

            <?php if ($mensagemErro): ?>
                <div class="alert alert-danger" style="border-radius: 12px; margin-bottom: 24px; box-shadow: 0 4px 12px rgba(220, 38, 38, 0.1);">
                    <span>⚠ <?php echo htmlspecialchars($mensagemErro); ?></span>
                    <button class="alert-close" onclick="this.parentElement.style.display='none'">&times;</button>
                </div>
            <?php endif; ?>

            <!-- ABA 1: LINHAS -->
            <div id="tab-linhas" class="tab-content">
                <div style="margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                    <div>
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 2px;">Linhas Cadastradas</h3>
                        <p style="color: #64748b; font-size: 0.88rem;">Lista das linhas de ônibus e transporte ativas no sistema.</p>
                    </div>
                    <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                        <button type="button" class="btn-import-action" onclick="openImportCsvModal('linhas')">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5" />
                            </svg>
                            Carregar Dados
                        </button>
                        <button type="button" class="btn-add-action" onclick="openNewModalForActiveTab()">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="18" height="18">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            Novo Registro
                        </button>
                    </div>
                </div>
                <div class="table-wrapper" style="overflow-x: auto; background: #ffffff; margin-bottom: 28px; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 4px 20px rgba(0,0,0,0.02);">
                    <table class="apps-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="text-align: left; padding: 14px 20px; width: 90px;">ID</th>
                                <th style="text-align: left; padding: 14px 20px; width: 140px;">Número</th>
                                <th style="text-align: left; padding: 14px 20px;">Descrição da Linha</th>
                                <th style="text-align: left; padding: 14px 20px;">Status</th>
                                <th style="text-align: center; padding: 14px 20px; width: 130px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($countLinhas > 0): ?>
                                <?php foreach ($linhas as $row): ?>
                                    <?php 
                                        $numDisplay = !empty($row['numero']) ? $formatNumeroLinha($row['numero']) : '—';
                                        $descDisplay = !empty($row['descricao']) ? $formatDescricaoLinha($row['descricao']) : (!empty($row['linha']) ? $formatDescricaoLinha($row['linha']) : '—');
                                        $isRowActive = !isset($row['ativo']) || (int)$row['ativo'] === 1;
                                    ?>
                                    <tr data-status="<?php echo $isRowActive ? '1' : '0'; ?>">
                                        <td style="padding: 14px 20px;"><span class="badge-id">#<?php echo $row['idLinha']; ?></span></td>
                                        <td style="padding: 14px 20px;"><span class="badge-numero" style="font-weight: 700; color: #0054A6; background: #eff6ff; padding: 4px 10px; border-radius: 6px; border: 1px solid #bfdbfe; display: inline-block;"><?php echo htmlspecialchars($numDisplay); ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 600; color: #1e293b;"><?php echo htmlspecialchars($descDisplay); ?></td>
                                        <td style="padding: 14px 20px;">
                                            <?php if ($isRowActive): ?>
                                                <span class="badge-status-active"><span class="status-dot"></span> Ativo</span>
                                            <?php else: ?>
                                                <span class="badge-status-inactive"><span class="status-dot"></span> Inativo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px; text-align: center;">
                                            <button type="button" class="btn-action-icon btn-action-edit" onclick='editLinha(<?php echo json_encode($row); ?>)' title="Editar Linha">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125" />
                                                </svg>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Deseja realmente excluir esta linha?');">
                                                <input type="hidden" name="action" value="delete_linha">
                                                <input type="hidden" name="idLinha" value="<?php echo $row['idLinha']; ?>">
                                                <button type="submit" class="btn-action-icon btn-action-delete" title="Excluir Linha">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="padding: 32px; text-align: center; color: #94a3b8;">
                                        <div style="font-size: 0.95rem; font-weight: 500;">Nenhuma linha cadastrada no momento.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ABA 2: LOCAIS -->
            <div id="tab-locais" class="tab-content" style="display: none;">
                <div style="margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between;">
                    <div>
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 2px;">Locais Cadastrados</h3>
                        <p style="color: #64748b; font-size: 0.88rem;">Terminais e estações de atendimento da rede.</p>
                    </div>
                    <button type="button" class="btn-add-action" onclick="openNewModalForActiveTab()">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="18" height="18">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        Novo Registro
                    </button>
                </div>
                <div class="table-wrapper" style="overflow-x: auto; background: #ffffff; margin-bottom: 28px; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 4px 20px rgba(0,0,0,0.02);">
                    <table class="apps-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="text-align: left; padding: 14px 20px; width: 100px;">ID</th>
                                <th style="text-align: left; padding: 14px 20px;">Nome do Local</th>
                                <th style="text-align: left; padding: 14px 20px;">Região</th>
                                <th style="text-align: left; padding: 14px 20px;">Status</th>
                                <th style="text-align: center; padding: 14px 20px; width: 130px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($countLocais > 0): ?>
                                <?php foreach ($locais as $row): ?>
                                    <?php $isRowActive = !isset($row['ativo']) || (int)$row['ativo'] === 1; ?>
                                    <tr data-status="<?php echo $isRowActive ? '1' : '0'; ?>">
                                        <td style="padding: 14px 20px;"><span class="badge-id">#<?php echo $row['idLocal']; ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 600; color: #1e293b;"><?php echo htmlspecialchars($row['local']); ?></td>
                                        <td style="padding: 14px 20px;"><span class="badge-region"><?php echo htmlspecialchars($row['regiao']); ?></span></td>
                                        <td style="padding: 14px 20px;">
                                            <?php if ($isRowActive): ?>
                                                <span class="badge-status-active"><span class="status-dot"></span> Ativo</span>
                                            <?php else: ?>
                                                <span class="badge-status-inactive"><span class="status-dot"></span> Inativo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px; text-align: center;">
                                            <button type="button" class="btn-action-icon btn-action-edit" onclick='editLocal(<?php echo json_encode($row); ?>)' title="Editar Local">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125" />
                                                </svg>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Deseja realmente excluir este local?');">
                                                <input type="hidden" name="action" value="delete_local">
                                                <input type="hidden" name="idLocal" value="<?php echo $row['idLocal']; ?>">
                                                <button type="submit" class="btn-action-icon btn-action-delete" title="Excluir Local">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="padding: 32px; text-align: center; color: #94a3b8;">
                                        <div style="font-size: 0.95rem; font-weight: 500;">Nenhum local cadastrado.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ABA 3: USUÁRIOS -->
            <div id="tab-usuarios" class="tab-content" style="display: none;">
                <div style="margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between;">
                    <div>
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 2px;">Usuários Cadastrados</h3>
                        <p style="color: #64748b; font-size: 0.88rem;">Gerencie os privilégios e dados das contas de acesso.</p>
                    </div>
                    <button type="button" class="btn-add-action" onclick="openNewModalForActiveTab()">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="18" height="18">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        Novo Registro
                    </button>
                </div>
                <div class="table-wrapper" style="overflow-x: auto; background: #ffffff; margin-bottom: 28px; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 4px 20px rgba(0,0,0,0.02);">
                    <table class="apps-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="text-align: left; padding: 14px 20px; width: 80px;">ID</th>
                                <th style="text-align: left; padding: 14px 20px;">Nome</th>
                                <th style="text-align: left; padding: 14px 20px;">Usuário</th>
                                <th style="text-align: left; padding: 14px 20px;">E-mail</th>
                                <th style="text-align: left; padding: 14px 20px;">Nível de Acesso</th>
                                <th style="text-align: left; padding: 14px 20px;">Status</th>
                                <th style="text-align: left; padding: 14px 20px;">Data de Cadastro</th>
                                <th style="text-align: center; padding: 14px 20px; width: 130px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($countUsuarios > 0): ?>
                                <?php foreach ($usuarios as $row): ?>
                                    <?php $isRowActive = !isset($row['ativo']) || (int)$row['ativo'] === 1; ?>
                                    <tr data-status="<?php echo $isRowActive ? '1' : '0'; ?>">
                                        <td style="padding: 14px 20px;"><span class="badge-id">#<?php echo $row['idusuarios']; ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 600; color: #1e293b;"><?php echo htmlspecialchars($row['nome']); ?></td>
                                        <td style="padding: 14px 20px;"><code style="background: #f1f5f9; padding: 2px 6px; border-radius: 4px; color: #475569;">@<?php echo htmlspecialchars($row['login']); ?></code></td>
                                        <td style="padding: 14px 20px; color: #475569;"><?php echo htmlspecialchars($row['email']); ?></td>
                                        <td style="padding: 14px 20px;">
                                            <?php 
                                            $userCargo = isset($row['cargo']) && !empty($row['cargo']) ? $row['cargo'] : '';
                                            if ($row['acesso'] == 1 || strcasecmp($userCargo, 'administrador') === 0): ?>
                                                <span class="badge-admin">Administrador</span>
                                            <?php elseif ($row['acesso'] == 2 || strcasecmp($userCargo, 'coordenador') === 0 || strcasecmp($userCargo, 'gerente') === 0): ?>
                                                <span class="badge-manager" style="background: #e0e7ff; color: #4338ca; border: 1px solid #c7d2fe; padding: 4px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">Coordenador</span>
                                            <?php elseif ($row['acesso'] == 3 || strcasecmp($userCargo, 'visualizador') === 0 || strcasecmp($userCargo, 'observador') === 0): ?>
                                                <span class="badge-observer" style="background: #ecfeff; color: #0e7490; border: 1px solid #a5f3fc; padding: 4px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">Visualizador</span>
                                            <?php elseif ($row['acesso'] == 4 || strcasecmp($userCargo, 'supervisor') === 0): ?>
                                                <span class="badge-supervisor" style="background: #fef3c7; color: #b45309; border: 1px solid #fde68a; padding: 4px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">Supervisor</span>
                                            <?php else: ?>
                                                <span class="badge-user">Usuário Padrão</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px;">
                                            <?php if ($isRowActive): ?>
                                                <span class="badge-status-active"><span class="status-dot"></span> Ativo</span>
                                            <?php else: ?>
                                                <span class="badge-status-inactive"><span class="status-dot"></span> Inativo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px; color: #64748b; font-size: 0.85rem;"><?php echo htmlspecialchars(date('d/m/Y H:i', strtotime($row['data']))); ?></td>
                                        <td style="padding: 14px 20px; text-align: center;">
                                            <button type="button" class="btn-action-icon btn-action-edit" onclick='editUsuario(<?php echo json_encode($row); ?>)' title="Editar Usuário">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125" />
                                                </svg>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Deseja excluir este usuário?');">
                                                <input type="hidden" name="action" value="delete_usuario">
                                                <input type="hidden" name="idusuarios" value="<?php echo $row['idusuarios']; ?>">
                                                <button type="submit" class="btn-action-icon btn-action-delete" title="Excluir Usuário">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" style="padding: 32px; text-align: center; color: #94a3b8;">
                                        <div style="font-size: 0.95rem; font-weight: 500;">Nenhum usuário cadastrado.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ABA 4: VEÍCULOS -->
            <div id="tab-veiculos" class="tab-content" style="display: none;">
                <div style="margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                    <div>
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 2px;">Veículos Cadastrados</h3>
                        <p style="color: #64748b; font-size: 0.88rem;">Frota de veículos e número de ordem registrado.</p>
                    </div>
                    <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                        <button type="button" class="btn-import-action" onclick="openImportCsvModal('veiculos')">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5" />
                            </svg>
                            Carregar Dados
                        </button>
                        <button type="button" class="btn-add-action" onclick="openNewModalForActiveTab()">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="18" height="18">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            Novo Registro
                        </button>
                    </div>
                </div>
                <div class="table-wrapper" style="overflow-x: auto; background: #ffffff; margin-bottom: 28px; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 4px 20px rgba(0,0,0,0.02);">
                    <table class="apps-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="text-align: left; padding: 14px 20px; width: 100px;">ID</th>
                                <th style="text-align: left; padding: 14px 20px;">Nome / Placa (AAA - 9X99)</th>
                                <th style="text-align: left; padding: 14px 20px; width: 160px;">Prefixo</th>
                                <th style="text-align: left; padding: 14px 20px; width: 130px;">Capacidade</th>
                                <th style="text-align: left; padding: 14px 20px;">Status</th>
                                <th style="text-align: center; padding: 14px 20px; width: 130px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($countVeiculos > 0): ?>
                                <?php foreach ($veiculos as $row): ?>
                                    <?php $isRowActive = !isset($row['ativo']) || (int)$row['ativo'] === 1; ?>
                                    <tr data-status="<?php echo $isRowActive ? '1' : '0'; ?>">
                                        <td style="padding: 14px 20px;"><span class="badge-id">#<?php echo $row['idVeiculo']; ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 700; color: #0f172a; font-family: monospace; font-size: 0.95rem;">
                                            <?php echo !empty($row['placa']) ? htmlspecialchars($row['placa']) : htmlspecialchars($row['prefixo']); ?>
                                        </td>
                                        <td style="padding: 14px 20px;"><span class="badge-numero" style="font-weight: 700; color: #0054A6; background: #eff6ff; padding: 4px 10px; border-radius: 6px; border: 1px solid #bfdbfe; display: inline-block;"><?php echo htmlspecialchars($row['prefixo']); ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 700; color: #334155;">
                                            <?php echo (!empty($row['capacidade']) && (int)$row['capacidade'] > 0) ? ((int)$row['capacidade'] . ' pas.') : '<span style="color:#94a3b8; font-weight:500;">Padrão</span>'; ?>
                                        </td>
                                        <td style="padding: 14px 20px;">
                                            <?php if ($isRowActive): ?>
                                                <span class="badge-status-active"><span class="status-dot"></span> Ativo</span>
                                            <?php else: ?>
                                                <span class="badge-status-inactive"><span class="status-dot"></span> Inativo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px; text-align: center;">
                                            <button type="button" class="btn-action-icon btn-action-edit" onclick='editVeiculo(<?php echo json_encode($row); ?>)' title="Editar Veículo">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125" />
                                                </svg>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Deseja excluir este veículo?');">
                                                <input type="hidden" name="action" value="delete_veiculo">
                                                <input type="hidden" name="idVeiculo" value="<?php echo $row['idVeiculo']; ?>">
                                                <button type="submit" class="btn-action-icon btn-action-delete" title="Excluir Veículo">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="padding: 32px; text-align: center; color: #94a3b8;">
                                        <div style="font-size: 0.95rem; font-weight: 500;">Nenhum veículo cadastrado.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ABA 5: EMPRESAS -->
            <div id="tab-empresas" class="tab-content" style="display: none;">
                <div style="margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between;">
                    <div>
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 2px;">Empresas Cadastradas</h3>
                        <p style="color: #64748b; font-size: 0.88rem;">Concessionárias e empresas operadoras de transporte.</p>
                    </div>
                    <button type="button" class="btn-add-action" onclick="openNewModalForActiveTab()">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="18" height="18">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        Novo Registro
                    </button>
                </div>
                <div class="table-wrapper" style="overflow-x: auto; background: #ffffff; margin-bottom: 28px; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 4px 20px rgba(0,0,0,0.02);">
                    <table class="apps-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="text-align: left; padding: 14px 20px; width: 90px;">ID</th>
                                <th style="text-align: left; padding: 14px 20px;">Nome da Empresa</th>
                                <th style="text-align: left; padding: 14px 20px;">Sistema Utilizado</th>
                                <th style="text-align: center; padding: 14px 20px; width: 130px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($countEmpresas > 0): ?>
                                <?php foreach ($empresas as $row): ?>
                                    <?php
                                        $eId       = isset($row['idEmpresa']) ? $row['idEmpresa'] : (isset($row['id']) ? $row['id'] : (isset($row['id_empresa']) ? $row['id_empresa'] : reset($row)));
                                        $eNome     = isset($row['nome']) ? $row['nome'] : (isset($row['empresa']) ? $row['empresa'] : '—');
                                        $eSysId    = isset($row['idSistema']) ? $row['idSistema'] : (isset($row['id_sistema']) ? $row['id_sistema'] : null);
                                        $eSysNome  = ($eSysId && isset($sistemasMap[$eSysId])) ? $sistemasMap[$eSysId] : (isset($row['sistema']) ? $row['sistema'] : '—');
                                    ?>
                                    <tr>
                                        <td style="padding: 14px 20px;"><span class="badge-id">#<?php echo htmlspecialchars($eId); ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 600; color: #1e293b;"><?php echo htmlspecialchars($eNome); ?></td>
                                        <td style="padding: 14px 20px;">
                                            <?php if ($eSysNome !== '—' && !empty($eSysNome)): ?>
                                                <span class="badge-system" style="background: #e0f2fe; color: #0369a1; font-weight: 600; padding: 4px 10px; border-radius: 6px; font-size: 0.85rem; border: 1px solid #bae6fd; display: inline-block;">
                                                    ⚡ <?php echo htmlspecialchars($eSysNome); ?>
                                                </span>
                                            <?php else: ?>
                                                <span style="color: #94a3b8; font-size: 0.85rem;">— Não informado</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px; text-align: center;">
                                            <button type="button" class="btn-action-icon btn-action-edit" onclick='editEmpresa(<?php echo json_encode($row); ?>)' title="Editar Empresa">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125" />
                                                </svg>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Deseja excluir esta empresa?');">
                                                <input type="hidden" name="action" value="delete_empresa">
                                                <input type="hidden" name="idEmpresa" value="<?php echo htmlspecialchars($eId); ?>">
                                                <button type="submit" class="btn-action-icon btn-action-delete" title="Excluir Empresa">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="padding: 32px; text-align: center; color: #94a3b8;">
                                        <div style="font-size: 0.95rem; font-weight: 500;">Nenhuma empresa cadastrada.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ABA 6: SISTEMAS -->
            <div id="tab-sistemas" class="tab-content" style="display: none;">
                <div style="margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between;">
                    <div>
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 2px;">Sistemas Cadastrados</h3>
                        <p style="color: #64748b; font-size: 0.88rem;">Sistemas e softwares operacionais de bilhetagem e gestão de transporte.</p>
                    </div>
                    <button type="button" class="btn-add-action" onclick="openNewModalForActiveTab()">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" width="18" height="18">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        Novo Registro
                    </button>
                </div>
                <div class="table-wrapper" style="overflow-x: auto; background: #ffffff; margin-bottom: 28px; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 4px 20px rgba(0,0,0,0.02);">
                    <table class="apps-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="text-align: left; padding: 14px 20px; width: 90px;">ID</th>
                                <th style="text-align: left; padding: 14px 20px;">Nome do Sistema</th>
                                <th style="text-align: left; padding: 14px 20px;">Descrição</th>
                                <th style="text-align: left; padding: 14px 20px;">Status</th>
                                <th style="text-align: center; padding: 14px 20px; width: 130px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($countSistemas > 0): ?>
                                <?php foreach ($sistemas as $row): ?>
                                    <?php
                                        $sId   = isset($row['idSistema']) ? $row['idSistema'] : (isset($row['id']) ? $row['id'] : (isset($row['id_sistema']) ? $row['id_sistema'] : reset($row)));
                                        $sNome = isset($row['nomeSistema']) ? $row['nomeSistema'] : (isset($row['nomSistema']) ? $row['nomSistema'] : (isset($row['nome']) ? $row['nome'] : (isset($row['sistema']) ? $row['sistema'] : '—')));
                                        $sDesc = isset($row['descricao']) ? $row['descricao'] : '—';
                                        $isRowActive = !isset($row['ativo']) || (int)$row['ativo'] === 1;
                                    ?>
                                    <tr data-status="<?php echo $isRowActive ? '1' : '0'; ?>">
                                        <td style="padding: 14px 20px;"><span class="badge-id">#<?php echo htmlspecialchars($sId); ?></span></td>
                                        <td style="padding: 14px 20px; font-weight: 700; color: #0284c7;"><?php echo htmlspecialchars($sNome); ?></td>
                                        <td style="padding: 14px 20px; color: #475569;"><?php echo htmlspecialchars($sDesc ?: '—'); ?></td>
                                        <td style="padding: 14px 20px;">
                                            <?php if ($isRowActive): ?>
                                                <span class="badge-status-active"><span class="status-dot"></span> Ativo</span>
                                            <?php else: ?>
                                                <span class="badge-status-inactive"><span class="status-dot"></span> Inativo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 14px 20px; text-align: center;">
                                            <button type="button" class="btn-action-icon btn-action-edit" onclick='editSistema(<?php echo json_encode($row); ?>)' title="Editar Sistema">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125" />
                                                </svg>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Deseja excluir este sistema?');">
                                                <input type="hidden" name="action" value="delete_sistema">
                                                <input type="hidden" name="idSistema" value="<?php echo htmlspecialchars($sId); ?>">
                                                <button type="submit" class="btn-action-icon btn-action-delete" title="Excluir Sistema">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="18" height="18">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="padding: 32px; text-align: center; color: #94a3b8;">
                                        <div style="font-size: 0.95rem; font-weight: 500;">Nenhum sistema cadastrado.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>

    <!-- ========================================== -->
    <!-- MODAIS DE CRIAÇÃO / EDIÇÃO                 -->
    <!-- ========================================== -->

    <!-- Modal Linha -->
    <div id="modal-linha" class="modal-backdrop">
        <div class="modal-card-premium">
            <form method="POST">
                <input type="hidden" name="active_tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                            </svg>
                        </div>
                        <h3 id="modal-linha-title">Nova Linha</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-linha')">&times;</button>
                </div>
                <div class="modal-body-premium">
                    <input type="hidden" name="action" id="linha-action" value="create_linha">
                    <input type="hidden" name="idLinha" id="linha-id">
                    <div class="form-group">
                        <label for="linha-numero" class="form-label">Número da Linha</label>
                        <input type="text" name="numero" id="linha-numero" class="form-control" placeholder="Ex: 0101-00 ou A102-B1" maxlength="7" pattern="[A-Za-z0-9]{4}-[A-Za-z0-9]{2}" title="Formato XXXX-XX onde X pode ser letra ou número" style="text-transform: uppercase;" oninput="formatLinhaNumeroInput(this)" required>
                        <small style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Formato: XXXX-XX (números ou letras)</small>
                    </div>
                    <div class="form-group">
                        <label for="linha-descricao" class="form-label">Nome / Descrição da Linha</label>
                        <input type="text" name="descricao" id="linha-descricao" class="form-control" placeholder="Ex: LAPA - GRAÇA" oninput="formatLinhaDescricaoInput(this)" style="text-transform: uppercase;" required>
                        <small style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Formato: ORIGEM - DESTINO (Ex: LAPA - GRAÇA)</small>
                    </div>
                    <div class="form-group">
                        <label for="linha-ativo" class="form-label">Status da Linha</label>
                        <select name="ativo" id="linha-ativo" class="form-control">
                            <option value="1">Ativo</option>
                            <option value="0">Inativo</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-linha')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Registro</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Local -->
    <div id="modal-local" class="modal-backdrop">
        <div class="modal-card-premium">
            <form method="POST">
                <input type="hidden" name="active_tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon" style="background: #ccfbf1; color: #0d9488;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0z" />
                            </svg>
                        </div>
                        <h3 id="modal-local-title">Novo Local</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-local')">&times;</button>
                </div>
                <div class="modal-body-premium">
                    <input type="hidden" name="action" id="local-action" value="create_local">
                    <input type="hidden" name="idLocal" id="local-id">
                    <div class="form-group">
                        <label for="local-input" class="form-label">Nome do Local</label>
                        <input type="text" name="local" id="local-input" class="form-control" placeholder="Ex: Estação Lapa" required>
                    </div>
                    <div class="form-group">
                        <label for="regiao-input" class="form-label">Região</label>
                        <input type="text" name="regiao" id="regiao-input" class="form-control" placeholder="Ex: Centro" required>
                    </div>
                    <div class="form-group">
                        <label for="local-ativo" class="form-label">Status do Local</label>
                        <select name="ativo" id="local-ativo" class="form-select">
                            <option value="1">Ativo</option>
                            <option value="0">Inativo</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-local')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Registro</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Usuário -->
    <div id="modal-usuario" class="modal-backdrop">
        <div class="modal-card-premium">
            <form method="POST">
                <input type="hidden" name="active_tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon" style="background: #faf5ff; color: #7c3aed;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0zM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632z" />
                            </svg>
                        </div>
                        <h3 id="modal-usuario-title">Novo Usuário</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-usuario')">&times;</button>
                </div>
                <div class="modal-body-premium">
                    <input type="hidden" name="action" id="usuario-action" value="create_usuario">
                    <input type="hidden" name="idusuarios" id="usuario-id">
                    <div class="form-group">
                        <label for="usuario-nome" class="form-label">Nome</label>
                        <input type="text" name="nome" id="usuario-nome" class="form-control" placeholder="Nome do usuário" required>
                    </div>
                    <div class="form-group">
                        <label for="usuario-login" class="form-label">Usuário</label>
                        <input type="text" name="login" id="usuario-login" class="form-control" placeholder="usuario" required>
                    </div>
                    <div class="form-group">
                        <label for="usuario-email" class="form-label">E-mail</label>
                        <input type="email" name="email" id="usuario-email" class="form-control" placeholder="usuario@email.com" required>
                    </div>
                    <div class="form-group">
                        <label for="usuario-senha" class="form-label">Senha <small id="senha-help" style="color: #64748b; display:none;">(deixe em branco para não alterar)</small></label>
                        <input type="password" name="senha" id="usuario-senha" class="form-control" placeholder="••••••••">
                    </div>
                    <div class="form-group">
                        <label for="usuario-acesso" class="form-label">Nível de Acesso / Cargo</label>
                        <select name="acesso" id="usuario-acesso" class="form-control">
                            <option value="0">Usuário Padrão (Pesquisador)</option>
                            <option value="2">Coordenador</option>
                            <option value="3">Visualizador (Somente Dashboard)</option>
                            <option value="4">Supervisor (Dashboard da Pesquisa + Observações)</option>
                            <option value="1">Administrador</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="usuario-ativo" class="form-label">Status da Conta</label>
                        <select name="ativo" id="usuario-ativo" class="form-control">
                            <option value="1">Ativo</option>
                            <option value="0">Inativo</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-usuario')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Usuário</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Veículo -->
    <div id="modal-veiculo" class="modal-backdrop">
        <div class="modal-card-premium">
            <form method="POST">
                <input type="hidden" name="active_tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon" style="background: #ffedd5; color: #ea580c;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm9 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM3.75 9h16.5m-16.5 0L5.25 4.5h13.5L20.25 9m-16.5 0v6.75A1.5 1.5 0 0 0 5.25 17.25h13.5a1.5 1.5 0 0 0 1.5-1.5V9" />
                            </svg>
                        </div>
                        <h3 id="modal-veiculo-title">Novo Veículo</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-veiculo')">&times;</button>
                </div>
                <div class="modal-body-premium">
                    <input type="hidden" name="action" id="veiculo-action" value="create_veiculo">
                    <input type="hidden" name="idVeiculo" id="veiculo-id">
                    <div class="form-group">
                        <label for="veiculo-placa" class="form-label">Nome / Placa do Veículo <span style="color: #ef4444;">*</span></label>
                        <input type="text" name="placa" id="veiculo-placa" class="form-control" placeholder="AAA-9X99" required maxlength="10" autocomplete="off" style="text-transform: uppercase; font-family: monospace; font-weight: 700; letter-spacing: 1px;">
                        <small style="color: #64748b; font-size: 0.78rem;">Formato obrigatório: <strong>AAA-9X99</strong></small>
                    </div>
                    <div class="form-group">
                        <label for="veiculo-prefixo" class="form-label">Prefixo / Número de Ordem (Opcional)</label>
                        <input type="text" name="prefixo" id="veiculo-prefixo" class="form-control" placeholder="Ex: 1001 (se vazio, usa a placa)">
                    </div>
                    <div class="form-group">
                        <label for="veiculo-capacidade" class="form-label">Capacidade de Passageiros (Opcional)</label>
                        <input type="number" name="capacidade" id="veiculo-capacidade" class="form-control" min="1" max="500" placeholder="Ex: 82">
                        <small style="color: #64748b; font-size: 0.78rem;">Usada para recalcular o percentual de ocupação deste veículo.</small>
                    </div>
                    <div class="form-group">
                        <label for="veiculo-ativo" class="form-label">Status do Veículo</label>
                        <select name="ativo" id="veiculo-ativo" class="form-control">
                            <option value="1">Ativo</option>
                            <option value="0">Inativo</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-veiculo')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Veículo</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Empresa -->
    <div id="modal-empresa" class="modal-backdrop">
        <div class="modal-card-premium">
            <form method="POST">
                <input type="hidden" name="active_tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon" style="background: #e0f2fe; color: #0284c7;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 21h19.5m-18-18v18m10.5-18v18m6-13.5V21M6.75 6.75h.75m-.75 3h.75m-.75 3h.75m3-6h.75m-.75 3h.75m-.75 3h.75M6.75 21v-3a1.5 1.5 0 0 1 1.5-1.5h3a1.5 1.5 0 0 1 1.5 1.5v3" />
                            </svg>
                        </div>
                        <h3 id="modal-empresa-title">Nova Empresa</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-empresa')">&times;</button>
                </div>
                <div class="modal-body-premium">
                    <input type="hidden" name="action" id="empresa-action" value="create_empresa">
                    <input type="hidden" name="idEmpresa" id="empresa-id">
                    <div class="form-group">
                        <label for="empresa-nome" class="form-label">Nome da Empresa</label>
                        <input type="text" name="nome" id="empresa-nome" class="form-control" placeholder="Ex: Viação Salvador Ltda" required>
                    </div>
                    <div class="form-group">
                        <label for="empresa-idsistema" class="form-label">Sistema Utilizado (Foreign Key)</label>
                        <select name="idSistema" id="empresa-idsistema" class="form-control">
                            <option value="">-- Nenhum / Não Informado --</option>
                            <?php foreach ($sistemas as $s): ?>
                                <?php 
                                    $sysOptId = isset($s['idSistema']) ? $s['idSistema'] : (isset($s['id']) ? $s['id'] : (isset($s['id_sistema']) ? $s['id_sistema'] : reset($s)));
                                    $sysOptNome = isset($s['nomeSistema']) ? $s['nomeSistema'] : (isset($s['nomSistema']) ? $s['nomSistema'] : (isset($s['nome']) ? $s['nome'] : (isset($s['sistema']) ? $s['sistema'] : 'Sistema #' . $sysOptId)));
                                ?>
                                <option value="<?php echo htmlspecialchars($sysOptId); ?>"><?php echo htmlspecialchars($sysOptNome); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-empresa')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Empresa</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Sistema -->
    <div id="modal-sistema" class="modal-backdrop">
        <div class="modal-card-premium">
            <form method="POST">
                <input type="hidden" name="active_tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon" style="background: #e0f2fe; color: #0284c7;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.75 3.104v5.714a2.25 2.25 0 0 1-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 0 1 4.5 0m0 0v5.714c0 .597.237 1.17.659 1.591L19 14.5M9.75 3.104c.251.023.501.05.75.082m5.25-.082c.25.023.5.05.75.082m-7.5 0a24.238 24.238 0 0 0-4.5.57M19 14.5A2.25 2.25 0 0 1 21.25 16.75v1.5A2.25 2.25 0 0 1 19 20.5H5a2.25 2.25 0 0 1-2.225-2.25v-1.5A2.25 2.25 0 0 1 5 14.5m14 0H5" />
                            </svg>
                        </div>
                        <h3 id="modal-sistema-title">Novo Sistema</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-sistema')">&times;</button>
                </div>
                <div class="modal-body-premium">
                    <input type="hidden" name="action" id="sistema-action" value="create_sistema">
                    <input type="hidden" name="idSistema" id="sistema-id">
                    <div class="form-group">
                        <label for="sistema-nome" class="form-label">Nome do Sistema</label>
                        <input type="text" name="nome" id="sistema-nome" class="form-control" placeholder="Ex: mobiApps, TransCard" required>
                    </div>
                    <div class="form-group">
                        <label for="sistema-descricao" class="form-label">Descrição / Observação</label>
                        <input type="text" name="descricao" id="sistema-descricao" class="form-control" placeholder="Ex: Sistema de Bilhetagem e Validação">
                    </div>
                    <div class="form-group">
                        <label for="sistema-ativo" class="form-label">Status do Sistema</label>
                        <select name="ativo" id="sistema-ativo" class="form-control">
                            <option value="1">Ativo</option>
                            <option value="0">Inativo</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-sistema')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Sistema</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Carregar Dados CSV -->
    <div id="modal-import-csv" class="modal-backdrop">
        <div class="modal-card-premium" style="max-width: 540px;">
            <form id="form-import-csv" method="POST" enctype="multipart/form-data" onsubmit="event.preventDefault(); promptConfirmImportCsv();">
                <input type="hidden" name="active_tab" id="import-csv-active-tab" class="input-active-tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                <input type="hidden" name="action" id="import-csv-action" value="import_csv_linhas">
                
                <div class="modal-header-premium">
                    <div class="modal-header-title">
                        <div class="modal-header-icon" style="background: #e0f2fe; color: #0284c7;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="22" height="22">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m6.75 12-3-3m0 0-3 3m3-3v6m-1.5-15H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                            </svg>
                        </div>
                        <h3 id="modal-import-csv-title">Carregar Dados via CSV</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('modal-import-csv')">&times;</button>
                </div>
                
                <div class="modal-body-premium">
                    <div id="import-csv-instructions" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 16px; margin-bottom: 18px; font-size: 0.88rem; color: #334155; line-height: 1.5;">
                        <!-- Conteúdo dinâmico via JS -->
                    </div>

                    <div class="form-group">
                        <label for="import-csv-file" class="form-label">Arquivo CSV <span style="color: #e11d48;">*</span></label>
                        <input type="file" name="csv_file" id="import-csv-file" class="form-control" accept=".csv, text/csv, text/plain, .txt" required style="padding: 10px 14px;">
                        <small style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Formatos aceitos: .csv (codificação UTF-8 ou ANSI/Windows-1252)</small>
                    </div>

                    <div class="form-group">
                        <label for="import-csv-delimiter" class="form-label">Separador de Colunas</label>
                        <select name="delimiter" id="import-csv-delimiter" class="form-control">
                            <option value="auto" selected>Detectar automaticamente (Recomendado)</option>
                            <option value=";">Ponto e vírgula (;)</option>
                            <option value=",">Vírgula (,)</option>
                            <option value="tab">Tabulação (Tab)</option>
                            <option value="|">Barra vertical (Pipe |)</option>
                        </select>
                        <small style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Padrão do Excel no Brasil geralmente usa ponto e vírgula (;).</small>
                    </div>

                    <div style="margin-top: 10px; padding-top: 10px; border-top: 1px dashed #e2e8f0; display: flex; align-items: center; justify-content: space-between;">
                        <span style="font-size: 0.82rem; color: #64748b;">Precisa de um modelo pronto?</span>
                        <button type="button" onclick="downloadTemplateCsv()" style="background: none; border: none; color: #0054A6; font-size: 0.84rem; font-weight: 600; cursor: pointer; text-decoration: underline; display: inline-flex; align-items: center; gap: 4px;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="14" height="14">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                            </svg>
                            Baixar Modelo CSV
                        </button>
                    </div>
                </div>

                <div class="modal-footer-premium">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('modal-import-csv')">Cancelar</button>
                    <button type="submit" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 6px;">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5" />
                        </svg>
                        Carregar Dados
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Pop-up de Confirmação -->
    <div id="modal-confirm-import" class="modal-backdrop" style="display: none; z-index: 10005;">
        <div class="modal-card-premium" style="max-width: 490px; text-align: center; padding: 26px 24px;">
            <div style="width: 58px; height: 58px; border-radius: 50%; background: #eff6ff; color: #0054A6; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px; border: 4px solid #dbeafe;">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="28" height="28">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" />
                </svg>
            </div>
            <h3 style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-bottom: 8px;">Confirmar Carregamento de Dados?</h3>
            <p id="confirm-import-text" style="color: #475569; font-size: 0.92rem; line-height: 1.55; margin-bottom: 22px;">
                <!-- Preenchido dinamicamente via JS -->
            </p>
            <div style="display: flex; gap: 12px; justify-content: center;">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modal-confirm-import')" style="padding: 10px 20px; font-weight: 600;">Voltar e Revisar</button>
                <button type="button" class="btn btn-primary" onclick="executeImportCsvSubmit()" style="padding: 10px 22px; font-weight: 600; background: linear-gradient(135deg, #003B7A 0%, #0054A6 100%);">Sim, Confirmar e Carregar</button>
            </div>
        </div>
    </div>

    <!-- Menu Hamburguer Slide-Out (Drawer Mobile Admin na Raiz do Body) -->
    <div class="cb-mobile-backdrop cb-mobile-only" id="cb-admin-mobile-backdrop" onclick="closeAdminMobileDrawer()"></div>
    <aside class="cb-mobile-drawer cb-mobile-only" id="cb-admin-mobile-drawer" aria-label="Menu Administrativo Mobile">
        <div class="cb-drawer-header">
            <div class="cb-drawer-user">
                <div class="user-avatar">
                    <?php echo htmlspecialchars($initials); ?>
                </div>
                <div class="user-info">
                    <h3><?php echo htmlspecialchars($loggedNome); ?></h3>
                    <p>@<?php echo htmlspecialchars($loggedLogin); ?> • Administrador</p>
                </div>
            </div>
            <button type="button" class="cb-drawer-close" onclick="closeAdminMobileDrawer()" aria-label="Fechar Menu">&times;</button>
        </div>

        <div class="cb-drawer-section-label">Gerenciar Cadastros</div>
        <nav class="cb-drawer-nav">
            <button type="button" class="cb-drawer-nav-item active" data-admin-tab="tab-linhas" onclick="switchTab('tab-linhas')">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                    </svg>
                    <span>Linhas</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $countLinhas; ?></span>
            </button>

            <button type="button" class="cb-drawer-nav-item" data-admin-tab="tab-locais" onclick="switchTab('tab-locais')">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0z" />
                    </svg>
                    <span>Locais</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $countLocais; ?></span>
            </button>

            <button type="button" class="cb-drawer-nav-item" data-admin-tab="tab-usuarios" onclick="switchTab('tab-usuarios')">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6 0 3.375 3.375 0 0 1 6 0zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0z" />
                    </svg>
                    <span>Usuários</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $countUsuarios; ?></span>
            </button>

            <button type="button" class="cb-drawer-nav-item" data-admin-tab="tab-veiculos" onclick="switchTab('tab-veiculos')">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm9 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM3.75 9h16.5m-16.5 0L5.25 4.5h13.5L20.25 9m-16.5 0v6.75A1.5 1.5 0 0 0 5.25 17.25h13.5a1.5 1.5 0 0 0 1.5-1.5V9" />
                    </svg>
                    <span>Veículos</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $countVeiculos; ?></span>
            </button>

            <button type="button" class="cb-drawer-nav-item" data-admin-tab="tab-empresas" onclick="switchTab('tab-empresas')">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 21h19.5m-18-18v18m10.5-18v18m6-13.5V21M6.75 6.75h.75m-.75 3h.75m-.75 3h.75m3-6h.75m-.75 3h.75m-.75 3h.75M6.75 21v-3a1.5 1.5 0 0 1 1.5-1.5h3a1.5 1.5 0 0 1 1.5 1.5v3" />
                    </svg>
                    <span>Empresas</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $countEmpresas; ?></span>
            </button>

            <button type="button" class="cb-drawer-nav-item" data-admin-tab="tab-sistemas" onclick="switchTab('tab-sistemas')">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.75 3.104v5.714a2.25 2.25 0 0 1-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 0 1 4.5 0m0 0v5.714c0 .597.237 1.17.659 1.591L19 14.5M9.75 3.104c.251.023.501.05.75.082m5.25-.082c.25.023.5.05.75.082m-7.5 0a24.238 24.238 0 0 0-4.5.57M19 14.5A2.25 2.25 0 0 1 21.25 16.75v1.5A2.25 2.25 0 0 1 19 20.5H5a2.25 2.25 0 0 1-2.225-2.25v-1.5A2.25 2.25 0 0 1 5 14.5m14 0H5" />
                    </svg>
                    <span>Sistemas</span>
                </span>
                <span class="cb-drawer-badge"><?php echo $countSistemas; ?></span>
            </button>

            <div class="cb-drawer-section-label" style="padding-left: 4px; margin-top: 8px;">Atalhos</div>
            <a href="index.php" class="cb-drawer-nav-item">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 15 3 9m0 0 6-6M3 9h12a6 6 0 0 1 0 12h-3" />
                    </svg>
                    <span>Voltar para Início</span>
                </span>
            </a>
        </nav>

        <div class="cb-drawer-footer">
            <a href="logout.php" class="cb-drawer-nav-item cb-drawer-logout">
                <span class="cb-item-left">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15M12 9l-3 3m0 0 3 3m-3-3h12.75" />
                    </svg>
                    <span>Sair da Conta</span>
                </span>
            </a>
        </div>
    </aside>

</body>
</html>
