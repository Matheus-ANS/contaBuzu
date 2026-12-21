<?php
/**
 * Conexão com o Banco de Dados contaBuzu
 */
@ini_set('display_errors', '1');
@ini_set('display_startup_errors', '1');

// Carregador de variáveis de ambiente compatível com OKD (process env) e .env local
if (file_exists(__DIR__ . '/../projeto/env_loader.php')) {
    require_once __DIR__ . '/../projeto/env_loader.php';
}

if (!function_exists('loadEnv')) {
    function loadEnv($path) {
        if (!file_exists($path) || !is_readable($path)) {
            return false;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return false;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0 || strpos($line, ';') === 0) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key   = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            if (strlen($value) >= 2
                && (($value[0] === '"' && $value[strlen($value) - 1] === '"')
                 || ($value[0] === "'" && $value[strlen($value) - 1] === "'"))) {
                $value = substr($value, 1, -1);
            }
            if ($key !== '' && getenv($key) === false && !isset($_ENV[$key]) && !isset($_SERVER[$key])) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
        return true;
    }
}

if (!function_exists('env')) {
    function env($key, $default = null) {
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }
        return $default;
    }
}

// Carrega o .env local do contaBuzu ou, como fallback, o .env da raiz/projeto (OKD)
if (file_exists(__DIR__ . '/.env')) {
    loadEnv(__DIR__ . '/.env');
} elseif (file_exists(__DIR__ . '/../projeto/.env')) {
    loadEnv(__DIR__ . '/../projeto/.env');
} elseif (file_exists(__DIR__ . '/../.env')) {
    loadEnv(__DIR__ . '/../.env');
}

$charset = 'utf8mb4';
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

// Configurações de conexão: variáveis de ambiente (OKD/container) ou .env local
$envHost = env('DB_HOST', '');
$envName = env('DB_NAME', 'bd_semob');
$envUser = env('DB_USER', 'root');
$envPass = env('DB_PASS', '');
$envPort = env('DB_PORT', '3306');

$dbConfigs = [];
if (!empty($envHost)) {
    $dbConfigs[] = [
        'host' => $envHost,
        'db'   => $envName,
        'user' => $envUser,
        'pass' => $envPass,
        'port' => $envPort,
    ];
}

// Fallbacks de conexão local padrão (sem credenciais sensíveis hardcoded)
$dbConfigs[] = [
    'host' => '127.0.0.1',
    'db'   => $envName ?: 'bd_semob',
    'user' => $envUser ?: 'root',
    'pass' => $envPass,
    'port' => $envPort ?: '3306',
];
$dbConfigs[] = [
    'host' => 'localhost',
    'db'   => $envName ?: 'bd_semob',
    'user' => $envUser ?: 'root',
    'pass' => $envPass,
    'port' => $envPort ?: '3306',
];

$host = $envHost ?: '127.0.0.1';
$pdo = null;
$lastException = null;

foreach ($dbConfigs as $cfg) {
    try {
        $portStr = !empty($cfg['port']) ? ";port={$cfg['port']}" : '';
        $dsn = "mysql:host={$cfg['host']}{$portStr};dbname={$cfg['db']};charset=$charset";
        $opts = $options + [PDO::ATTR_TIMEOUT => 5];
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], $opts);
        $host = $cfg['host'];
        break;
    } catch (\PDOException $ex) {
        $lastException = $ex;
    }
}

try {
    if (!$pdo) {
        throw $lastException ?: new \PDOException("Não foi possível estabelecer conexão com o banco de dados.");
    }
    
    // Garantir que a coluna 'ativo' existe na tabela cb_usuarios
    try {
        $stmtUser = $pdo->query("SHOW COLUMNS FROM cb_usuarios LIKE 'ativo'");
        if ($stmtUser && count($stmtUser->fetchAll()) === 0) {
            $pdo->exec("ALTER TABLE cb_usuarios ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
        }
    } catch (\PDOException $ex) {
        // Ignora se a tabela ainda não tiver sido criada
    } catch (\Exception $ex) {
        // Ignora em versões PHP/PDO legadas
    }

    // Garantir que a coluna 'cargo' existe na tabela cb_usuarios
    try {
        $stmtCargo = $pdo->query("SHOW COLUMNS FROM cb_usuarios LIKE 'cargo'");
        if ($stmtCargo && count($stmtCargo->fetchAll()) === 0) {
            $pdo->exec("ALTER TABLE cb_usuarios ADD COLUMN cargo VARCHAR(50) NULL DEFAULT 'Pesquisador' AFTER acesso");
            $pdo->exec("UPDATE cb_usuarios SET cargo = 'Administrador' WHERE acesso = 1");
            $pdo->exec("UPDATE cb_usuarios SET cargo = 'Gerente' WHERE acesso = 2");
            $pdo->exec("UPDATE cb_usuarios SET cargo = 'Pesquisador' WHERE acesso = 0 OR acesso IS NULL");
        }
    } catch (\PDOException $ex) {
    } catch (\Exception $ex) {
    }

    // Garantir que as colunas 'numero', 'descricao' e 'ativo' existem na tabela cb_linha
    try {
        $stmtLinha = $pdo->query("SHOW COLUMNS FROM cb_linha");
        if ($stmtLinha) {
            $colsLinha = $stmtLinha->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($colsLinha) && count($colsLinha) > 0) {
                if (!in_array('numero', $colsLinha)) {
                    $pdo->exec("ALTER TABLE cb_linha ADD COLUMN numero VARCHAR(50) NULL AFTER idLinha");
                }
                if (!in_array('descricao', $colsLinha)) {
                    $pdo->exec("ALTER TABLE cb_linha ADD COLUMN descricao VARCHAR(255) NULL");
                    if (in_array('linha', $colsLinha)) {
                        $pdo->exec("UPDATE cb_linha SET descricao = linha WHERE descricao IS NULL OR descricao = ''");
                    }
                }
                if (!in_array('idEmpresa', $colsLinha)) {
                    $pdo->exec("ALTER TABLE cb_linha ADD COLUMN idEmpresa INT NULL");
                }
                if (!in_array('ativo', $colsLinha)) {
                    $pdo->exec("ALTER TABLE cb_linha ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
                }
                if (in_array('linha', $colsLinha)) {
                    try {
                        $pdo->exec("ALTER TABLE cb_linha MODIFY COLUMN linha VARCHAR(255) NULL DEFAULT ''");
                    } catch (\Exception $exL) {}
                }
                if (in_array('descrição', $colsLinha)) {
                    try {
                        $pdo->exec("ALTER TABLE cb_linha MODIFY COLUMN `descrição` VARCHAR(255) NULL DEFAULT ''");
                    } catch (\Exception $exD) {}
                }
            }
        }
    } catch (\PDOException $ex) {
        // Ignora se a tabela ainda não tiver sido criada
    } catch (\Exception $ex) {
        // Ignora em versões PHP/PDO legadas
    }

    // Garantir que as colunas 'ativo' e 'idEmpresa' existem na tabela cb_veiculo
    try {
        $targetVeicTable = 'cb_veiculo';
        $checkVeic = $pdo->query("SHOW TABLES LIKE 'cb_veiculo'");
        if (!$checkVeic || count($checkVeic->fetchAll()) === 0) {
            $checkOld = $pdo->query("SHOW TABLES LIKE 'veiculo'");
            if ($checkOld && count($checkOld->fetchAll()) > 0) {
                $targetVeicTable = 'veiculo';
            }
        }
        $stmtVeic = $pdo->query("SHOW COLUMNS FROM `$targetVeicTable`");
        if ($stmtVeic) {
            $colsVeic = $stmtVeic->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($colsVeic) && count($colsVeic) > 0) {
                if (!in_array('idEmpresa', $colsVeic)) {
                    $pdo->exec("ALTER TABLE `$targetVeicTable` ADD COLUMN idEmpresa INT NULL");
                }
                if (!in_array('ativo', $colsVeic)) {
                    $pdo->exec("ALTER TABLE `$targetVeicTable` ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
                }
                if (!in_array('capacidade', $colsVeic)) {
                    $pdo->exec("ALTER TABLE `$targetVeicTable` ADD COLUMN capacidade INT NULL DEFAULT NULL");
                }
                try {
                    $pdo->exec("ALTER TABLE `$targetVeicTable` MODIFY COLUMN placa VARCHAR(50) NULL");
                    $pdo->exec("ALTER TABLE `$targetVeicTable` MODIFY COLUMN prefixo VARCHAR(50) NOT NULL");
                } catch (\Exception $exCol) {}
            }
        }
        if ($targetVeicTable === 'cb_veiculo') {
            $checkLegacyVeic = $pdo->query("SHOW TABLES LIKE 'veiculo'");
            if ($checkLegacyVeic && count($checkLegacyVeic->fetchAll()) > 0) {
                $colsLegacyV = $pdo->query("SHOW COLUMNS FROM `veiculo`")->fetchAll(PDO::FETCH_COLUMN);
                if (is_array($colsLegacyV) && !in_array('capacidade', $colsLegacyV)) {
                    $pdo->exec("ALTER TABLE `veiculo` ADD COLUMN capacidade INT NULL DEFAULT NULL");
                }
            }
        }
    } catch (\PDOException $ex) {
    } catch (\Exception $ex) {
    }

    // Garantir que a tabela cb_empresa existe e possui as colunas necessárias
    try {
        $targetEmpTable = 'cb_empresa';
        $checkEmp = $pdo->query("SHOW TABLES LIKE 'cb_empresa'");
        if (!$checkEmp || count($checkEmp->fetchAll()) === 0) {
            $checkOldEmp = $pdo->query("SHOW TABLES LIKE 'empresa'");
            if ($checkOldEmp && count($checkOldEmp->fetchAll()) > 0) {
                $targetEmpTable = 'empresa';
            }
        }

        $stmtEmpresaCols = $pdo->query("SHOW COLUMNS FROM `$targetEmpTable`");
        if ($stmtEmpresaCols) {
            $colsE = $stmtEmpresaCols->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($colsE) && count($colsE) > 0) {
                if (!in_array('idEmpresa', $colsE) && !in_array('id', $colsE) && !in_array('id_empresa', $colsE)) {
                    $pdo->exec("ALTER TABLE `$targetEmpTable` ADD COLUMN idEmpresa INT AUTO_INCREMENT PRIMARY KEY FIRST");
                }
                if (!in_array('nome', $colsE) && !in_array('empresa', $colsE)) {
                    $pdo->exec("ALTER TABLE `$targetEmpTable` ADD COLUMN nome VARCHAR(255) NOT NULL DEFAULT ''");
                }
                if (!in_array('idSistema', $colsE) && !in_array('id_sistema', $colsE) && !in_array('idsistema', $colsE) && !in_array('sistema', $colsE)) {
                    $pdo->exec("ALTER TABLE `$targetEmpTable` ADD COLUMN idSistema INT NULL");
                }
            }
        }
    } catch (\PDOException $ex) {
    } catch (\Exception $ex) {
    }

    // Garantir que a tabela cb_sistema existe e possui as colunas necessárias
    try {
        $targetSysTable = 'cb_sistema';
        $checkSys = $pdo->query("SHOW TABLES LIKE 'cb_sistema'");
        if (!$checkSys || count($checkSys->fetchAll()) === 0) {
            $checkOldSys = $pdo->query("SHOW TABLES LIKE 'sistema'");
            if ($checkOldSys && count($checkOldSys->fetchAll()) > 0) {
                $targetSysTable = 'sistema';
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS cb_sistema (
                    idSistema INT AUTO_INCREMENT PRIMARY KEY,
                    nomeSistema VARCHAR(255) NOT NULL,
                    descricao VARCHAR(255) NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        }

        $stmtSistema = $pdo->query("SHOW COLUMNS FROM `$targetSysTable`");
        if ($stmtSistema) {
            $colsSistema = $stmtSistema->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($colsSistema) && count($colsSistema) > 0) {
                if (!in_array('idSistema', $colsSistema) && !in_array('id', $colsSistema) && !in_array('id_sistema', $colsSistema)) {
                    $pdo->exec("ALTER TABLE `$targetSysTable` ADD COLUMN idSistema INT AUTO_INCREMENT PRIMARY KEY FIRST");
                }
                if (!in_array('nomeSistema', $colsSistema) && !in_array('nomSistema', $colsSistema) && !in_array('nome', $colsSistema) && !in_array('sistema', $colsSistema)) {
                    $pdo->exec("ALTER TABLE `$targetSysTable` ADD COLUMN nomeSistema VARCHAR(255) NOT NULL DEFAULT ''");
                }
                if (!in_array('descricao', $colsSistema)) {
                    $pdo->exec("ALTER TABLE `$targetSysTable` ADD COLUMN descricao VARCHAR(255) NULL");
                }
                if (!in_array('ativo', $colsSistema)) {
                    $pdo->exec("ALTER TABLE `$targetSysTable` ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
                }
            }
        }
    } catch (\PDOException $ex) {
    } catch (\Exception $ex) {
    }

    // Garantir que a tabela cb_locais existe
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_locais (
            idLocal INT AUTO_INCREMENT PRIMARY KEY,
            local VARCHAR(255) NOT NULL,
            regiao VARCHAR(255) NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmtLocCol = $pdo->query("SHOW COLUMNS FROM cb_locais");
        if ($stmtLocCol) {
            $colsLoc = $stmtLocCol->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($colsLoc) && !in_array('ativo', $colsLoc)) {
                $pdo->exec("ALTER TABLE cb_locais ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1");
            }
        }
    } catch (\PDOException $ex) {
    } catch (\Exception $ex) {
    }


    // Garantir que a tabela cb_veiculoPesquisado existe
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_veiculoPesquisado (
            idVeiculoPesquisado INT AUTO_INCREMENT PRIMARY KEY,
            idPesquisa INT NOT NULL,
            idVeiculo INT NOT NULL,
            ordem INT NULL DEFAULT 0,
            KEY idx_vp_pesquisa (idPesquisa),
            KEY idx_vp_veiculo (idVeiculo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Exception $ex) {}

    // Garantir colunas na tabela cb_contagem (justificativa e idVeiculoPesquisado anulável)
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_contagem (
            idContagem INT AUTO_INCREMENT PRIMARY KEY,
            idPesquisa INT NOT NULL,
            idVeiculoPesquisado INT NULL,
            idUsuario INT NOT NULL,
            quantidade FLOAT NOT NULL DEFAULT 0,
            justificativa TEXT NULL,
            dataHora DATETIME NOT NULL,
            KEY idx_contagem_pesquisa (idPesquisa),
            KEY idx_contagem_usuario (idUsuario)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmtCont = $pdo->query("SHOW COLUMNS FROM cb_contagem");
        if ($stmtCont) {
            $colsC = $stmtCont->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('justificativa', $colsC)) {
                $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN justificativa TEXT NULL");
            }
            if (!in_array('dataHora', $colsC)) {
                $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN dataHora DATETIME NULL");
            }
            if (!in_array('observacao', $colsC)) {
                $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN observacao TEXT NULL");
            } else {
                try { $pdo->exec("ALTER TABLE cb_contagem MODIFY COLUMN observacao TEXT NULL"); } catch (\Exception $exObs) {}
            }
            if (!in_array('observacao_resolvida', $colsC)) {
                $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN observacao_resolvida TINYINT(1) NOT NULL DEFAULT 0");
            }
            try {
                $pdo->exec("ALTER TABLE cb_contagem MODIFY COLUMN idVeiculoPesquisado INT(11) NULL");
            } catch (\Exception $exN) {}
        }
    } catch (\Exception $ex) {}

    // Garantir que a tabela cb_solicitacoesCorrecao existe para o fluxo de aprovação de supervisores
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_solicitacoesCorrecao (
            idSolicitacao INT AUTO_INCREMENT PRIMARY KEY,
            idContagem INT NOT NULL,
            idUsuarioSolicitante INT NOT NULL,
            idUsuarioDestino INT NOT NULL,
            quantidade INT NOT NULL,
            justificativa TEXT NOT NULL,
            status VARCHAR(50) NOT NULL DEFAULT 'pendente',
            motivoResposta TEXT NULL,
            idUsuarioResposta INT NULL,
            dataSolicitacao DATETIME NOT NULL,
            dataResposta DATETIME NULL,
            KEY idx_destino_status (idUsuarioDestino, status),
            KEY idx_solicitante (idUsuarioSolicitante),
            KEY idx_contagem (idContagem)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\PDOException $ex) {
    } catch (\Exception $ex) {
    }

    // =========================================================================
    // ESTRUTURA PARA PESQUISAS GERENCIADAS (GERENTES, LINHAS, LOCAIS E PESQUISADORES)
    // =========================================================================
    try {
        // 1. Atualizar colunas de cb_pesquisa
        $stmtPesqCols = $pdo->query("SHOW COLUMNS FROM cb_pesquisa");
        if ($stmtPesqCols) {
            $colsP = $stmtPesqCols->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('nome', $colsP)) {
                $pdo->exec("ALTER TABLE cb_pesquisa ADD COLUMN nome VARCHAR(255) NULL AFTER idPesquisa");
            }
            if (!in_array('idGerente', $colsP)) {
                $pdo->exec("ALTER TABLE cb_pesquisa ADD COLUMN idGerente INT NULL AFTER nome");
            }
            try {
                $pdo->exec("ALTER TABLE cb_pesquisa MODIFY COLUMN idLinha INT(11) NULL");
                $pdo->exec("ALTER TABLE cb_pesquisa MODIFY COLUMN idLocal INT(11) NULL");
                $pdo->exec("ALTER TABLE cb_pesquisa MODIFY COLUMN idSistema INT(11) NULL DEFAULT 5");
                $pdo->exec("ALTER TABLE cb_pesquisa MODIFY COLUMN tipoContagem VARCHAR(50) NULL DEFAULT 'Percentual'");
                $pdo->exec("ALTER TABLE cb_pesquisa MODIFY COLUMN tipoOperacao VARCHAR(50) NULL DEFAULT 'Embarque'");
                $pdo->exec("ALTER TABLE cb_pesquisa MODIFY COLUMN condTempo VARCHAR(50) NULL DEFAULT 'Bom'");
            } catch (\Exception $exModP) {}
        }

        // 2. Criar tabelas associativas N:N
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_linhas (
            idPesquisa INT NOT NULL,
            idLinha INT NOT NULL,
            PRIMARY KEY (idPesquisa, idLinha),
            KEY idx_pl_linha (idLinha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_locais (
            idPesquisa INT NOT NULL,
            idLocal INT NOT NULL,
            PRIMARY KEY (idPesquisa, idLocal),
            KEY idx_ploc_local (idLocal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_usuarios (
            idPesquisa INT NOT NULL,
            idUsuario INT NOT NULL,
            PRIMARY KEY (idPesquisa, idUsuario),
            KEY idx_pu_usuario (idUsuario)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_supervisores (
            idPesquisa INT NOT NULL,
            idUsuario INT NOT NULL,
            PRIMARY KEY (idPesquisa, idUsuario),
            KEY idx_psup_usuario (idUsuario)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_visualizadores (
            idPesquisa INT NOT NULL,
            idUsuario INT NOT NULL,
            PRIMARY KEY (idPesquisa, idUsuario),
            KEY idx_pvis_usuario (idUsuario)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        try {
            $pdo->exec("UPDATE cb_usuarios SET cargo = 'Visualizador' WHERE acesso = 3 OR LOWER(COALESCE(cargo, '')) = 'observador'");
            $pdo->exec("UPDATE cb_usuarios SET cargo = 'Coordenador' WHERE acesso = 2 OR LOWER(COALESCE(cargo, '')) = 'gerente'");
        } catch (\Exception $exRenVis) {}

        try {
            $chkModoCont = $pdo->query("SHOW COLUMNS FROM cb_pesquisa LIKE 'modoContagem'");
            if (!$chkModoCont || count($chkModoCont->fetchAll()) === 0) {
                $pdo->exec("ALTER TABLE cb_pesquisa ADD COLUMN modoContagem VARCHAR(20) NOT NULL DEFAULT 'livre'");
            }
        } catch (\Exception $exModoCont) {}

        try {
            $chkObsGeralP = $pdo->query("SHOW COLUMNS FROM cb_pesquisa LIKE 'observacaoGeral'");
            if (!$chkObsGeralP || count($chkObsGeralP->fetchAll()) === 0) {
                $pdo->exec("ALTER TABLE cb_pesquisa ADD COLUMN observacaoGeral TEXT NULL");
            }
        } catch (\Exception $exObsGeralP) {}

        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_veiculos (
            idPesquisa INT NOT NULL,
            idVeiculo INT NOT NULL,
            PRIMARY KEY (idPesquisa, idVeiculo),
            KEY idx_pveic_veiculo (idVeiculo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2.1. Nova tabela de atuação/sessão do pesquisador (uma linha por pesquisa iniciada pelo pesquisador)
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_pesquisa_pesquisador (
            idPesquisaPesquisador INT AUTO_INCREMENT PRIMARY KEY,
            idPesquisa INT NOT NULL,
            idUsuario INT NOT NULL,
            idLinha INT NULL,
            idLocal INT NULL,
            idVeiculo INT NULL,
            viagem VARCHAR(50) NULL,
            tipoOperacao VARCHAR(50) NULL DEFAULT 'Embarque',
            tipoContagem VARCHAR(50) NULL DEFAULT 'Percentual',
            condTempo VARCHAR(50) NULL DEFAULT 'Bom',
            turno VARCHAR(50) NULL DEFAULT 'Matutino',
            totalPassageiros FLOAT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'ativa',
            dataInicio DATETIME NOT NULL,
            dataFim DATETIME NULL,
            KEY idx_pp_pesquisa (idPesquisa),
            KEY idx_pp_usuario_status (idUsuario, status),
            KEY idx_pp_linha (idLinha),
            KEY idx_pp_local (idLocal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2.2. Sessão auxiliar legada (mantida vazia/opcional caso scripts externos consultem)
        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_sessao_pesquisador (
            idUsuario INT PRIMARY KEY,
            idPesquisa INT NOT NULL,
            idLinha INT NULL,
            idLocal INT NULL,
            idVeiculo INT NULL,
            viagem VARCHAR(50) NULL,
            tipoTransporte VARCHAR(50) NULL,
            tipoOperacao VARCHAR(50) NULL,
            tipoContagem VARCHAR(50) NULL,
            condTempo VARCHAR(50) NULL,
            turno VARCHAR(50) NULL,
            totalPassageiros FLOAT NOT NULL DEFAULT 0,
            dataInicio DATETIME NOT NULL,
            KEY idx_sp_pesquisa (idPesquisa)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2.3. Vincular cb_veiculoPesquisado também ao idPesquisaPesquisador
        try {
            $colsVP = $pdo->query("SHOW COLUMNS FROM cb_veiculoPesquisado")->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($colsVP) && !in_array('idPesquisaPesquisador', $colsVP)) {
                $pdo->exec("ALTER TABLE cb_veiculoPesquisado ADD COLUMN idPesquisaPesquisador INT NULL AFTER idPesquisa");
                try { $pdo->exec("ALTER TABLE cb_veiculoPesquisado ADD KEY idx_vp_pp (idPesquisaPesquisador)"); } catch (\Exception $exIdxVp) {}
            }
        } catch (\Exception $exVpCol) {}

        // 3. Migrar dados existentes para cb_pesquisa_pesquisador e reestruturar cb_contagem e cb_pesquisa
        $colsCNow = $pdo->query("SHOW COLUMNS FROM cb_contagem")->fetchAll(PDO::FETCH_COLUMN);
        $colsPNow = $pdo->query("SHOW COLUMNS FROM cb_pesquisa")->fetchAll(PDO::FETCH_COLUMN);

        if (is_array($colsPNow) && in_array('idLinha', $colsPNow)) {
            // Normalizações preliminares antes de migrar
            $pdo->exec("UPDATE cb_pesquisa SET nome = CONCAT('Pesquisa #', idPesquisa) WHERE nome IS NULL OR nome = ''");
            $pdo->exec("UPDATE cb_pesquisa SET idGerente = COALESCE(idUsuario, 1) WHERE idGerente IS NULL");
            $pdo->exec("INSERT IGNORE INTO cb_pesquisa_linhas (idPesquisa, idLinha) SELECT idPesquisa, idLinha FROM cb_pesquisa WHERE idLinha IS NOT NULL AND idLinha > 0");
            $pdo->exec("INSERT IGNORE INTO cb_pesquisa_locais (idPesquisa, idLocal) SELECT idPesquisa, idLocal FROM cb_pesquisa WHERE idLocal IS NOT NULL AND idLocal > 0");
            $pdo->exec("INSERT IGNORE INTO cb_pesquisa_usuarios (idPesquisa, idUsuario) SELECT idPesquisa, idUsuario FROM cb_pesquisa WHERE idUsuario IS NOT NULL AND idUsuario > 0");
        }

        if (is_array($colsCNow) && !in_array('idPesquisaPesquisador', $colsCNow)) {
            $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN idPesquisaPesquisador INT NULL AFTER idContagem");
            try { $pdo->exec("ALTER TABLE cb_contagem ADD KEY idx_cont_pp (idPesquisaPesquisador)"); } catch (\Exception $exIdxC) {}
        }

        // Colunas de solicitação de correção estruturada em cb_contagem + tabela cb_observacoes_gerais
        if (is_array($colsCNow)) {
            if (!in_array('obs_tipo_erro', $colsCNow)) {
                try { $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN obs_tipo_erro VARCHAR(30) NULL"); } catch (\Exception $e) {}
            }
            if (!in_array('obs_novo_id_veiculo', $colsCNow)) {
                try { $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN obs_novo_id_veiculo INT NULL"); } catch (\Exception $e) {}
            }
            if (!in_array('obs_nova_quantidade', $colsCNow)) {
                try { $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN obs_nova_quantidade INT NULL"); } catch (\Exception $e) {}
            }
            if (!in_array('obs_status', $colsCNow)) {
                try { $pdo->exec("ALTER TABLE cb_contagem ADD COLUMN obs_status VARCHAR(20) NULL"); } catch (\Exception $e) {}
            }
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS cb_observacoes_gerais (
            idObsGeral INT AUTO_INCREMENT PRIMARY KEY,
            idPesquisa INT NOT NULL,
            idPesquisaPesquisador INT NULL,
            idUsuario INT NOT NULL,
            idLinha INT NULL,
            idLocal INT NULL,
            idVeiculo INT NULL,
            horaPassagem VARCHAR(16) NOT NULL,
            quantidade INT NOT NULL DEFAULT 0,
            viagem VARCHAR(20) NULL,
            tipoOperacao VARCHAR(30) NULL,
            tipoContagem VARCHAR(30) NULL,
            justificativa TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            idSuperiorDecisao INT NULL,
            dataCriacao DATETIME NULL,
            dataDecisao DATETIME NULL,
            KEY idx_og_pesq (idPesquisa),
            KEY idx_og_status (status),
            KEY idx_og_usu (idUsuario)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Migrar registros de cb_contagem que ainda possuem colunas antigas e não têm idPesquisaPesquisador
        $colsCAfterAdd = $pdo->query("SHOW COLUMNS FROM cb_contagem")->fetchAll(PDO::FETCH_COLUMN);
        if (is_array($colsCAfterAdd) && in_array('idPesquisa', $colsCAfterAdd) && in_array('idUsuario', $colsCAfterAdd)) {
            $rowsLegacyC = $pdo->query("
                SELECT c.idContagem, c.idPesquisa, c.idUsuario, c.idLinha, c.idLocal, c.tipoOperacao, c.condTempo, c.tipoContagem, c.dataHora,
                       p.viagem as pViagem, " . (in_array('turno', $colsPNow) ? "p.turno" : "'Matutino'") . " as pTurno,
                       " . (in_array('idLinha', $colsPNow) ? "p.idLinha" : "NULL") . " as pLinha,
                       " . (in_array('idLocal', $colsPNow) ? "p.idLocal" : "NULL") . " as pLocal,
                       " . (in_array('tipoOperacao', $colsPNow) ? "p.tipoOperacao" : "'Embarque'") . " as pTipoOp,
                       " . (in_array('condTempo', $colsPNow) ? "p.condTempo" : "'Bom'") . " as pCondTempo,
                       " . (in_array('tipoContagem', $colsPNow) ? "p.tipoContagem" : "'Percentual'") . " as pTipoCont,
                       p.dataInicio as pDataInicio, p.dataFim as pDataFim
                FROM cb_contagem c
                LEFT JOIN cb_pesquisa p ON c.idPesquisa = p.idPesquisa
                WHERE c.idPesquisaPesquisador IS NULL
                ORDER BY c.idContagem ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($rowsLegacyC)) {
                $mapGroupPP = [];
                $stmtInsPP = $pdo->prepare("
                    INSERT INTO cb_pesquisa_pesquisador
                        (idPesquisa, idUsuario, idLinha, idLocal, idVeiculo, viagem, tipoOperacao, tipoContagem, condTempo, turno, totalPassageiros, status, dataInicio, dataFim)
                    VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, 0, 'encerrada', ?, ?)
                ");
                $stmtUpdCPP = $pdo->prepare("UPDATE cb_contagem SET idPesquisaPesquisador = ? WHERE idContagem = ?");
                foreach ($rowsLegacyC as $rc) {
                    $pId = (int)$rc['idPesquisa'];
                    $uId = (int)$rc['idUsuario'];
                    $lId = !empty($rc['idLinha']) ? (int)$rc['idLinha'] : (!empty($rc['pLinha']) ? (int)$rc['pLinha'] : null);
                    $locId = !empty($rc['idLocal']) ? (int)$rc['idLocal'] : (!empty($rc['pLocal']) ? (int)$rc['pLocal'] : null);
                    $tOp = !empty($rc['tipoOperacao']) ? $rc['tipoOperacao'] : (!empty($rc['pTipoOp']) ? $rc['pTipoOp'] : 'Embarque');
                    $cTmp = !empty($rc['condTempo']) ? $rc['condTempo'] : (!empty($rc['pCondTempo']) ? $rc['pCondTempo'] : 'Bom');
                    $tCnt = !empty($rc['tipoContagem']) ? $rc['tipoContagem'] : (!empty($rc['pTipoCont']) ? $rc['pTipoCont'] : 'Percentual');
                    $viag = !empty($rc['pViagem']) ? $rc['pViagem'] : null;
                    $turn = !empty($rc['pTurno']) ? $rc['pTurno'] : 'Matutino';
                    $dtIni = !empty($rc['dataHora']) ? $rc['dataHora'] : (!empty($rc['pDataInicio']) ? $rc['pDataInicio'] : date('Y-m-d H:i:s'));
                    $dtFim = !empty($rc['pDataFim']) ? $rc['pDataFim'] : null;

                    $gk = "$pId|$uId|" . ($lId ?? 0) . "|" . ($locId ?? 0) . "|$tOp|$cTmp|$tCnt";
                    if (!isset($mapGroupPP[$gk])) {
                        $stmtInsPP->execute([$pId, $uId, $lId, $locId, $viag, $tOp, $tCnt, $cTmp, $turn, $dtIni, $dtFim]);
                        $mapGroupPP[$gk] = (int)$pdo->lastInsertId();
                    }
                    $stmtUpdCPP->execute([$mapGroupPP[$gk], (int)$rc['idContagem']]);
                }
            }
        }

        // Migrar eventuais sessões ativas de cb_sessao_pesquisador para cb_pesquisa_pesquisador
        try {
            $sessRows = $pdo->query("SELECT * FROM cb_sessao_pesquisador")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($sessRows)) {
                $stmtChkAct = $pdo->prepare("SELECT idPesquisaPesquisador FROM cb_pesquisa_pesquisador WHERE idUsuario = ? AND idPesquisa = ? AND status = 'ativa' LIMIT 1");
                $stmtInsAct = $pdo->prepare("
                    INSERT INTO cb_pesquisa_pesquisador
                        (idPesquisa, idUsuario, idLinha, idLocal, idVeiculo, viagem, tipoOperacao, tipoContagem, condTempo, turno, totalPassageiros, status, dataInicio)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ativa', ?)
                ");
                foreach ($sessRows as $sr) {
                    $stmtChkAct->execute([(int)$sr['idUsuario'], (int)$sr['idPesquisa']]);
                    if (!$stmtChkAct->fetchColumn()) {
                        $stmtInsAct->execute([
                            (int)$sr['idPesquisa'],
                            (int)$sr['idUsuario'],
                            !empty($sr['idLinha']) ? (int)$sr['idLinha'] : null,
                            !empty($sr['idLocal']) ? (int)$sr['idLocal'] : null,
                            !empty($sr['idVeiculo']) ? (int)$sr['idVeiculo'] : null,
                            $sr['viagem'] ?? null,
                            $sr['tipoOperacao'] ?? 'Embarque',
                            $sr['tipoContagem'] ?? 'Percentual',
                            $sr['condTempo'] ?? 'Bom',
                            $sr['turno'] ?? 'Matutino',
                            (float)($sr['totalPassageiros'] ?? 0),
                            $sr['dataInicio'] ?? date('Y-m-d H:i:s')
                        ]);
                    }
                }
            }
        } catch (\Exception $exMigSess) {}

        // Preencher cb_veiculoPesquisado.idPesquisaPesquisador quando ainda nulo
        try {
            $pdo->exec("
                UPDATE cb_veiculoPesquisado vp
                JOIN (
                    SELECT c.idVeiculoPesquisado, MAX(c.idPesquisaPesquisador) as idPP
                    FROM cb_contagem c
                    WHERE c.idVeiculoPesquisado IS NOT NULL AND c.idPesquisaPesquisador IS NOT NULL
                    GROUP BY c.idVeiculoPesquisado
                ) x ON vp.idVeiculoPesquisado = x.idVeiculoPesquisado
                SET vp.idPesquisaPesquisador = x.idPP
                WHERE vp.idPesquisaPesquisador IS NULL
            ");
        } catch (\Exception $exUpdVpPP) {}

        // 4. Remover colunas específicas antigas de cb_contagem (mantendo idContagem, idPesquisaPesquisador, idVeiculoPesquisado, quantidade, dataHora, justificativa, observacao, observacao_resolvida)
        $colsContDrop = ['idPesquisa', 'idLinha', 'idLocal', 'tipoOperacao', 'condTempo', 'tipoContagem', 'idUsuario'];
        $colsCAtual = $pdo->query("SHOW COLUMNS FROM cb_contagem")->fetchAll(PDO::FETCH_COLUMN);
        if (is_array($colsCAtual) && array_intersect($colsContDrop, $colsCAtual)) {
            $stmtFksC = $pdo->prepare("
                SELECT DISTINCT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cb_contagem'
                  AND COLUMN_NAME IN ('idPesquisa','idLinha','idLocal','idUsuario')
                  AND REFERENCED_TABLE_NAME IS NOT NULL
            ");
            $stmtFksC->execute();
            foreach ($stmtFksC->fetchAll(PDO::FETCH_COLUMN) as $fkName) {
                try { $pdo->exec("ALTER TABLE cb_contagem DROP FOREIGN KEY `$fkName`"); } catch (\Exception $exFk) {}
            }
            foreach ($colsContDrop as $colDrop) {
                if (in_array($colDrop, $colsCAtual)) {
                    try { $pdo->exec("ALTER TABLE cb_contagem DROP COLUMN `$colDrop`"); } catch (\Exception $exCol) {}
                }
            }
        }

        // 5. Remover colunas específicas antigas de cb_pesquisa (mantendo idPesquisa, nome, idGerente, idSistema, viagem, tipoTransporte, status, totalPassageiros, dataInicio, dataFim)
        $colsPesqDrop = ['idLinha', 'idLocal', 'tipoContagem', 'tipoOperacao', 'condTempo', 'idUsuario', 'idVeiculo', 'idEmpresa', 'turno'];
        $colsPAtual = $pdo->query("SHOW COLUMNS FROM cb_pesquisa")->fetchAll(PDO::FETCH_COLUMN);
        if (is_array($colsPAtual) && array_intersect($colsPesqDrop, $colsPAtual)) {
            $stmtFksP = $pdo->prepare("
                SELECT DISTINCT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cb_pesquisa'
                  AND COLUMN_NAME IN ('idLinha','idLocal','idUsuario','idVeiculo','idEmpresa')
                  AND REFERENCED_TABLE_NAME IS NOT NULL
            ");
            $stmtFksP->execute();
            foreach ($stmtFksP->fetchAll(PDO::FETCH_COLUMN) as $fkNameP) {
                try { $pdo->exec("ALTER TABLE cb_pesquisa DROP FOREIGN KEY `$fkNameP`"); } catch (\Exception $exFkP) {}
            }
            foreach ($colsPesqDrop as $colDropP) {
                if (in_array($colDropP, $colsPAtual)) {
                    try { $pdo->exec("ALTER TABLE cb_pesquisa DROP COLUMN `$colDropP`"); } catch (\Exception $exColP) {}
                }
            }
        }

        // 6. Views de compatibilidade legada (atualizadas após a reestruturação)
        try {
            $pdo->exec("CREATE OR REPLACE VIEW pesquisa AS SELECT * FROM cb_pesquisa");
            $pdo->exec("CREATE OR REPLACE VIEW usuarios AS SELECT * FROM cb_usuarios");
            $pdo->exec("CREATE OR REPLACE VIEW linha AS SELECT * FROM cb_linha");
            $pdo->exec("CREATE OR REPLACE VIEW veiculo AS SELECT * FROM cb_veiculo");
            $pdo->exec("CREATE OR REPLACE VIEW contagem AS SELECT * FROM cb_contagem");
            $pdo->exec("CREATE OR REPLACE VIEW locais AS SELECT * FROM cb_locais");
            $pdo->exec("CREATE OR REPLACE VIEW veiculoPesquisado AS SELECT * FROM cb_veiculoPesquisado");
        } catch (\Exception $exViews) {}
    } catch (\PDOException $exGerente) {
        error_log("Erro na migração de pesquisas/gerentes: " . $exGerente->getMessage());
    } catch (\Exception $exGerente) {
        error_log("Erro na migração de pesquisas/gerentes: " . $exGerente->getMessage());
    }
} catch (\PDOException $e) {
    die("
    <div style='font-family: Arial, sans-serif; padding: 40px; text-align: center; color: #721c24; background: #f8d7da; border: 1px solid #f5c6cb; border-radius: 8px; margin: 40px auto; max-width: 600px;'>
        <h2>Erro de Conexão com o Banco de Dados</h2>
        <p>Não foi possível conectar ao banco de dados <strong>" . htmlspecialchars($envName) . "</strong> no servidor <code>" . htmlspecialchars($host) . "</code>.</p>
        <p><small style='color: #666;'>" . htmlspecialchars($e->getMessage()) . "</small></p>
    </div>
    ");
}
