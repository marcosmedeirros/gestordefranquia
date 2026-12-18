<?php
/**
 * Schema Migration System
 * Verifica e cria/atualiza schema automaticamente
 */

require_once __DIR__ . '/db.php';

function runMigrations() {
    $pdo = db();

    $slugify = function (string $name): string {
        $s = trim($name);
        if ($s === '') return '';
        $s = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim($s ?? '', '-');
        return $s ?: '';
    };
    
    // Array de migrações com nome único para rastrear execução
    $migrations = [
        'create_ouvidoria_messages' => [
            'sql' => "CREATE TABLE IF NOT EXISTS ouvidoria_messages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                message TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ouvidoria_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_rumors' => [
            'sql' => "CREATE TABLE IF NOT EXISTS rumors (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                team_id INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                content TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_rumors_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_rumors_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                INDEX idx_rumors_league_created (league, created_at),
                INDEX idx_rumors_team (team_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_rumor_admin_comments' => [
            'sql' => "CREATE TABLE IF NOT EXISTS rumor_admin_comments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                content TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_rumor_admin_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                INDEX idx_rumor_admin_league_created (league, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_initdraft_sessions' => [
            'sql' => "CREATE TABLE IF NOT EXISTS initdraft_sessions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                status ENUM('setup', 'in_progress', 'completed') DEFAULT 'setup',
                current_round INT DEFAULT 1,
                current_pick INT DEFAULT 1,
                total_rounds INT DEFAULT 5,
                daily_schedule_enabled TINYINT(1) NOT NULL DEFAULT 0,
                daily_schedule_start_date DATE NULL,
                daily_clock_start_time TIME NOT NULL DEFAULT '19:30:00',
                daily_pick_minutes INT NOT NULL DEFAULT 10,
                daily_last_opened_date DATE NULL,
                access_token VARCHAR(64) NOT NULL UNIQUE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                started_at DATETIME NULL,
                completed_at DATETIME NULL,
                FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                UNIQUE KEY uniq_season_initdraft (season_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_initdraft_pool' => [
            'sql' => "CREATE TABLE IF NOT EXISTS initdraft_pool (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                position ENUM('PG','SG','SF','PF','C') NOT NULL,
                secondary_position ENUM('PG','SG','SF','PF','C') NULL,
                age INT NOT NULL,
                ovr INT NOT NULL,
                photo_url VARCHAR(255) NULL,
                bio TEXT NULL,
                strengths TEXT NULL,
                weaknesses TEXT NULL,
                draft_status ENUM('available','drafted') DEFAULT 'available',
                drafted_by_team_id INT NULL,
                draft_order INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_initdraft_pool_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                CONSTRAINT fk_initdraft_pool_team FOREIGN KEY (drafted_by_team_id) REFERENCES teams(id) ON DELETE SET NULL,
                INDEX idx_initdraft_pool_season_status (season_id, draft_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_initdraft_order' => [
            'sql' => "CREATE TABLE IF NOT EXISTS initdraft_order (
                id INT AUTO_INCREMENT PRIMARY KEY,
                initdraft_session_id INT NOT NULL,
                team_id INT NOT NULL,
                original_team_id INT NOT NULL,
                pick_position INT NOT NULL,
                round INT NOT NULL DEFAULT 1,
                picked_player_id INT NULL,
                picked_at DATETIME NULL,
                deadline_at DATETIME NULL,
                traded_from_team_id INT NULL,
                notes VARCHAR(255) NULL,
                CONSTRAINT fk_initdraft_order_session FOREIGN KEY (initdraft_session_id) REFERENCES initdraft_sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_initdraft_order_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT fk_initdraft_order_orig FOREIGN KEY (original_team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT fk_initdraft_order_player FOREIGN KEY (picked_player_id) REFERENCES initdraft_pool(id) ON DELETE SET NULL,
                CONSTRAINT fk_initdraft_order_traded FOREIGN KEY (traded_from_team_id) REFERENCES teams(id) ON DELETE SET NULL,
                UNIQUE KEY uniq_initdraft_position (initdraft_session_id, round, pick_position),
                INDEX idx_initdraft_team (initdraft_session_id, team_id),
                INDEX idx_initdraft_order (initdraft_session_id, round, pick_position)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_leagues' => [
            'condition' => "SELECT 1 FROM information_schema.TABLES WHERE TABLE_NAME = 'leagues'",
            'sql' => "CREATE TABLE IF NOT EXISTS leagues (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL UNIQUE,
                description VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_league_settings' => [
            'sql' => "CREATE TABLE IF NOT EXISTS league_settings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL UNIQUE,
                cap_min INT NOT NULL DEFAULT 0,
                cap_max INT NOT NULL DEFAULT 0,
                max_trades INT NOT NULL DEFAULT 3,
                edital TEXT NULL,
                edital_file VARCHAR(255) NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_league_settings_league (league)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_sprints' => [
            'sql' => "CREATE TABLE IF NOT EXISTS sprints (
                id INT AUTO_INCREMENT PRIMARY KEY,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                sprint_number INT NOT NULL,
                start_year INT NULL,
                start_date DATE NOT NULL,
                end_date DATE NULL,
                status ENUM('active','completed') DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_league_sprint (league, sprint_number)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_league_sprint_config' => [
            'sql' => "CREATE TABLE IF NOT EXISTS league_sprint_config (
                league ENUM('ELITE','NEXT','RISE','ROOKIE') PRIMARY KEY,
                max_seasons INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'seed_league_settings' => [
            'sql' => "INSERT IGNORE INTO league_settings (league, cap_min, cap_max, max_trades) VALUES
                ('ELITE', 618, 648, 3),
                ('NEXT', 618, 648, 3),
                ('RISE', 618, 648, 3),
                ('ROOKIE', 618, 648, 3);"
        ],
        'seed_league_sprint_config' => [
            // INSERT IGNORE (não ON DUPLICATE KEY UPDATE): essa migração roda em toda
            // request (via ensureSchema/runMigrations) — sobrescrever aqui apagaria
            // qualquer max_seasons configurado manualmente em Admin. Só semeia o
            // valor padrão pra liga que ainda não tem linha nenhuma.
            'sql' => "INSERT IGNORE INTO league_sprint_config (league, max_seasons) VALUES
                ('ELITE', 25),
                ('NEXT', 20),
                ('RISE', 15),
                ('ROOKIE', 15);"
        ],
        'insert_leagues' => [
            'condition' => "SELECT COUNT(*) as cnt FROM leagues",
            'sql' => "INSERT IGNORE INTO leagues (name, description) VALUES 
                ('ELITE', 'Liga Elite - Jogadores experientes'),
                ('NEXT', 'Liga Next - Jogadores intermediários avançados'),
                ('RISE', 'Liga Rise - Jogadores intermediários'),
                ('ROOKIE', 'Liga Rookie - Jogadores iniciantes');"
        ],
        'create_users' => [
            'sql' => "CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                email VARCHAR(190) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                photo_url VARCHAR(255) NULL,
                phone VARCHAR(30) NULL,
                user_type ENUM('jogador','admin') NOT NULL DEFAULT 'jogador',
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                email_verified TINYINT(1) NOT NULL DEFAULT 0,
                verification_token VARCHAR(64) DEFAULT NULL,
                reset_token VARCHAR(64) DEFAULT NULL,
                reset_token_expiry DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_league (league),
                INDEX idx_user_phone (phone)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_divisions' => [
            'sql' => "CREATE TABLE IF NOT EXISTS divisions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(80) NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                importance INT DEFAULT 0,
                champions TEXT NULL,
                UNIQUE KEY uniq_division_league (name, league),
                INDEX idx_division_league (league)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
    'create_teams' => [
            'sql' => "CREATE TABLE IF NOT EXISTS teams (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
        current_cycle INT NOT NULL DEFAULT 1,
                conference ENUM('LESTE','OESTE') NULL,
                name VARCHAR(120) NOT NULL,
                city VARCHAR(120) NOT NULL,
                mascot VARCHAR(120) NOT NULL,
                photo_url VARCHAR(255) NULL,
                division_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_team_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_team_division FOREIGN KEY (division_id) REFERENCES divisions(id) ON DELETE SET NULL,
                INDEX idx_team_league (league),
                INDEX idx_team_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_players' => [
            'sql' => "CREATE TABLE IF NOT EXISTS players (
                id INT AUTO_INCREMENT PRIMARY KEY,
                team_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                age INT NOT NULL,
                seasons_in_league INT NOT NULL DEFAULT 0,
                position VARCHAR(20) NOT NULL,
                secondary_position VARCHAR(20) NULL,
                role ENUM('Titular','Banco','Outro','G-League') NOT NULL DEFAULT 'Titular',
                available_for_trade TINYINT(1) NOT NULL DEFAULT 0,
                ovr INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_player_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                INDEX idx_player_team (team_id),
                INDEX idx_player_ovr (ovr)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_picks' => [
            'sql' => "CREATE TABLE IF NOT EXISTS picks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                team_id INT NOT NULL,
                original_team_id INT NOT NULL,
                season_year INT NOT NULL,
                round ENUM('1','2') NOT NULL,
                season_id INT NULL,
                auto_generated TINYINT(1) NOT NULL DEFAULT 0,
                last_owner_team_id INT NULL,
                notes VARCHAR(255) NULL,
                CONSTRAINT fk_pick_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT fk_pick_original_team FOREIGN KEY (original_team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT fk_pick_last_owner_team FOREIGN KEY (last_owner_team_id) REFERENCES teams(id) ON DELETE SET NULL,
                CONSTRAINT fk_pick_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE SET NULL,
                INDEX idx_pick_season (season_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_drafts' => [
            'sql' => "CREATE TABLE IF NOT EXISTS drafts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                year INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_draft_year_league (year, league),
                INDEX idx_draft_league (league)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_draft_players' => [
            'sql' => "CREATE TABLE IF NOT EXISTS draft_players (
                id INT AUTO_INCREMENT PRIMARY KEY,
                draft_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                position VARCHAR(20) NOT NULL,
                age INT NOT NULL,
                ovr INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_draft_player_draft FOREIGN KEY (draft_id) REFERENCES drafts(id) ON DELETE CASCADE,
                INDEX idx_draft_player_draft (draft_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_seasons' => [
            'sql' => "CREATE TABLE IF NOT EXISTS seasons (
                id INT AUTO_INCREMENT PRIMARY KEY,
                sprint_id INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                season_number INT NOT NULL,
                year INT NOT NULL,
                start_date DATE NULL,
                end_date DATE NULL,
                status ENUM('draft','regular','playoffs','completed') DEFAULT 'draft',
                current_phase VARCHAR(50) DEFAULT 'draft',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_season_sprint FOREIGN KEY (sprint_id) REFERENCES sprints(id) ON DELETE CASCADE,
                INDEX idx_season_league (league),
                INDEX idx_season_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_draft_pool' => [
            'sql' => "CREATE TABLE IF NOT EXISTS draft_pool (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                position ENUM('PG','SG','SF','PF','C') NOT NULL,
                secondary_position ENUM('PG','SG','SF','PF','C') NULL,
                age INT NOT NULL,
                ovr INT NOT NULL,
                photo_url VARCHAR(255) NULL,
                bio TEXT NULL,
                strengths TEXT NULL,
                weaknesses TEXT NULL,
                draft_status ENUM('available','drafted') DEFAULT 'available',
                drafted_by_team_id INT NULL,
                draft_order INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_draft_pool_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                CONSTRAINT fk_draft_pool_team FOREIGN KEY (drafted_by_team_id) REFERENCES teams(id) ON DELETE SET NULL,
                INDEX idx_draft_pool_season_status (season_id, draft_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_player_favorites' => [
            'sql' => "CREATE TABLE IF NOT EXISTS player_favorites (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                player_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user_player (user_id, player_id),
                INDEX idx_pf_user (user_id),
                CONSTRAINT fk_pf_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_pf_player FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_season_standings' => [
            'sql' => "CREATE TABLE IF NOT EXISTS season_standings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT NOT NULL,
                wins INT DEFAULT 0,
                losses INT DEFAULT 0,
                points_for INT DEFAULT 0,
                points_against INT DEFAULT 0,
                position INT NULL,
                conference VARCHAR(50) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_standings_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                CONSTRAINT fk_standings_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                UNIQUE KEY uniq_season_team (season_id, team_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_team_ranking_points' => [
            'sql' => "CREATE TABLE IF NOT EXISTS team_ranking_points (
                id INT AUTO_INCREMENT PRIMARY KEY,
                team_id INT NOT NULL,
                season_id INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                regular_season_points INT DEFAULT 0,
                playoff_champion TINYINT(1) DEFAULT 0,
                playoff_runner_up TINYINT(1) DEFAULT 0,
                playoff_conference_finals TINYINT(1) DEFAULT 0,
                playoff_second_round TINYINT(1) DEFAULT 0,
                playoff_first_round TINYINT(1) DEFAULT 0,
                playoff_points INT DEFAULT 0,
                awards_count INT DEFAULT 0,
                awards_points INT DEFAULT 0,
                points INT DEFAULT 0,
                reason VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_rank_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT fk_rank_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                INDEX idx_rank_team (team_id),
                INDEX idx_rank_season (season_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_waivers' => [
            'sql' => "CREATE TABLE IF NOT EXISTS waivers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT NOT NULL,
                player_id INT NOT NULL,
                claim_order INT DEFAULT 0,
                status ENUM('pending','approved','denied') DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_waivers_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                CONSTRAINT fk_waivers_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT fk_waivers_player FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE,
                INDEX idx_waivers_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_awards' => [
            'sql' => "CREATE TABLE IF NOT EXISTS awards (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_year INT NOT NULL,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                award_name VARCHAR(120) NOT NULL,
                team_id INT,
                player_name VARCHAR(120),
                points INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_awards_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL,
                INDEX idx_awards_season (season_year),
                INDEX idx_awards_league (league),
                INDEX idx_awards_team (team_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_playoff_results' => [
            'sql' => "CREATE TABLE IF NOT EXISTS playoff_results (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT NOT NULL,
                position ENUM('champion','runner_up','conference_final','second_round','first_round') NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_playoff_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                CONSTRAINT fk_playoff_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                INDEX idx_playoff_season (season_id),
                INDEX idx_playoff_team (team_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_season_awards' => [
            'sql' => "CREATE TABLE IF NOT EXISTS season_awards (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT,
                award_type VARCHAR(50) NOT NULL,
                player_name VARCHAR(120) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_award_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                CONSTRAINT fk_award_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL,
                INDEX idx_award_season (season_id),
                INDEX idx_award_team (team_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_directives' => [
            'sql' => "CREATE TABLE IF NOT EXISTS directives (
                id INT AUTO_INCREMENT PRIMARY KEY,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                directive_name VARCHAR(120) NOT NULL,
                deadline DATE NOT NULL,
                description TEXT,
                active TINYINT(1) DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_directive_league (league)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_trades' => [
            'sql' => "CREATE TABLE IF NOT EXISTS trades (
                id INT AUTO_INCREMENT PRIMARY KEY,
                from_team_id INT NOT NULL,
                to_team_id INT NOT NULL,
                status ENUM('pending','accepted','rejected','cancelled','countered') DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                notes TEXT,
                FOREIGN KEY (from_team_id) REFERENCES teams(id) ON DELETE CASCADE,
                FOREIGN KEY (to_team_id) REFERENCES teams(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_trade_items' => [
            'sql' => "CREATE TABLE IF NOT EXISTS trade_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                trade_id INT NOT NULL,
                player_id INT NULL,
                pick_id INT NULL,
                from_team TINYINT(1) DEFAULT 1,
                FOREIGN KEY (trade_id) REFERENCES trades(id) ON DELETE CASCADE,
                FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE,
                FOREIGN KEY (pick_id) REFERENCES picks(id) ON DELETE CASCADE,
                INDEX idx_trade_items_trade (trade_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_draft_round2_offers' => [
            'sql' => "CREATE TABLE IF NOT EXISTS draft_round2_offers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                draft_session_id INT NOT NULL,
                team_id INT NOT NULL,
                player_id INT NOT NULL,
                claimed_pick INT NOT NULL,
                status ENUM('pending','won','lost') DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                resolved_at TIMESTAMP NULL,
                FOREIGN KEY (draft_session_id) REFERENCES draft_sessions(id) ON DELETE CASCADE,
                FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                FOREIGN KEY (player_id) REFERENCES draft_pool(id) ON DELETE CASCADE,
                INDEX idx_r2offer_session_status (draft_session_id, status),
                INDEX idx_r2offer_player (player_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_site_games' => [
            'sql' => "CREATE TABLE IF NOT EXISTS site_games (
                slug VARCHAR(80) NOT NULL PRIMARY KEY,
                active TINYINT(1) NOT NULL DEFAULT 1,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        'create_waitlist_requests' => [
            'sql' => "CREATE TABLE IF NOT EXISTS waitlist_requests (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                phone VARCHAR(30) NOT NULL,
                token VARCHAR(64) NOT NULL UNIQUE,
                status ENUM('pending','link_sent','registered','dismissed') NOT NULL DEFAULT 'pending',
                link_sent_at DATETIME NULL,
                registered_user_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_waitlist_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ]
    ];

    $executed = 0;
    $errors = [];

    foreach ($migrations as $name => $migration) {
        try {
            // Executar a migração
            $pdo->exec($migration['sql']);
            $executed++;
            // Sucesso não vai pro log: isto roda a cada minuto e eram 35 linhas
            // por vez — 99% do error_log da conta em 18/12/2026 (656 mil linhas).
        } catch (PDOException $e) {
            $errors[] = "{$name}: " . $e->getMessage();
            error_log("[MIGRATION] ✗ {$name} falhou: " . $e->getMessage());
        }
    }

    // Ajustes de schema legado
    try {
        $hasPlayoffPosition = $pdo->query("SHOW COLUMNS FROM playoff_results LIKE 'playoff_position'")->fetch();
        if ($hasPlayoffPosition) {
            $pdo->exec("ALTER TABLE playoff_results CHANGE playoff_position position ENUM('champion','runner_up','conference_final','second_round','first_round') NOT NULL");
        }
        $hasSeasonId = $pdo->query("SHOW COLUMNS FROM playoff_results LIKE 'season_id'")->fetch();
        if (!$hasSeasonId) {
            $pdo->exec("ALTER TABLE playoff_results ADD COLUMN season_id INT NOT NULL AFTER id");
            $pdo->exec("ALTER TABLE playoff_results ADD CONSTRAINT fk_playoff_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE");
        }
        $hasSeasonYear = $pdo->query("SHOW COLUMNS FROM playoff_results LIKE 'season_year'")->fetch();
        if ($hasSeasonYear) {
            $pdo->exec("ALTER TABLE playoff_results DROP COLUMN season_year");
        }
        $hasLeague = $pdo->query("SHOW COLUMNS FROM playoff_results LIKE 'league'")->fetch();
        if ($hasLeague) {
            $pdo->exec("ALTER TABLE playoff_results DROP COLUMN league");
        }
        $hasPoints = $pdo->query("SHOW COLUMNS FROM playoff_results LIKE 'points'")->fetch();
        if ($hasPoints) {
            $pdo->exec("ALTER TABLE playoff_results DROP COLUMN points");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_playoff_results: " . $e->getMessage();
    }

    try {
        $hasSubject = $pdo->query("SHOW COLUMNS FROM ouvidoria_messages LIKE 'subject'")->fetch();
        if (!$hasSubject) {
            $pdo->exec("ALTER TABLE ouvidoria_messages ADD COLUMN subject VARCHAR(40) NOT NULL DEFAULT 'Reclamação' AFTER message");
            $pdo->exec("ALTER TABLE ouvidoria_messages ADD INDEX idx_ouvidoria_subject (subject)");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_ouvidoria_subject: " . $e->getMessage();
    }

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS season_awards (
            id INT AUTO_INCREMENT PRIMARY KEY,
            season_id INT NOT NULL,
            team_id INT,
            award_type VARCHAR(50) NOT NULL,
            player_name VARCHAR(120) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_award_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
            CONSTRAINT fk_award_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL,
            INDEX idx_award_season (season_id),
            INDEX idx_award_team (team_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (PDOException $e) {
        $errors[] = "ajuste_season_awards: " . $e->getMessage();
    }

    try {
        $hasSeasonHistory = $pdo->query("SHOW TABLES LIKE 'season_history'")->fetch();
        if ($hasSeasonHistory) {
            $hasNbaCup = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'nba_cup_team_id'")->fetch();
            if (!$hasNbaCup) {
                $hasRoyTeam = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'roy_team_id'")->fetch();
                $afterColumn = $hasRoyTeam ? 'roy_team_id' : 'sixth_man_team_id';
                $pdo->exec("ALTER TABLE season_history ADD COLUMN nba_cup_team_id INT NULL AFTER {$afterColumn}");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_season_history_nba_cup: " . $e->getMessage();
    }

    try {
        $hasPhone = $pdo->query("SHOW COLUMNS FROM users LIKE 'phone'")->fetch();
        if (!$hasPhone) {
            $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(30) NULL AFTER photo_url, ADD INDEX idx_user_phone (phone)");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_users_phone: " . $e->getMessage();
    }

    try {
        $hasGamesUserId = $pdo->query("SHOW COLUMNS FROM users LIKE 'games_user_id'")->fetch();
        if (!$hasGamesUserId) {
            $pdo->exec("ALTER TABLE users ADD COLUMN games_user_id INT NULL AFTER phone, ADD INDEX idx_games_user_id (games_user_id)");
        }
        $hasGamesLinkedAt = $pdo->query("SHOW COLUMNS FROM users LIKE 'games_linked_at'")->fetch();
        if (!$hasGamesLinkedAt) {
            $pdo->exec("ALTER TABLE users ADD COLUMN games_linked_at DATETIME NULL AFTER games_user_id");
        }
        $hasGamesTapasSyncedAt = $pdo->query("SHOW COLUMNS FROM users LIKE 'games_tapas_synced_at'")->fetch();
        if (!$hasGamesTapasSyncedAt) {
            $pdo->exec("ALTER TABLE users ADD COLUMN games_tapas_synced_at DATETIME NULL AFTER games_linked_at");
        }
        $hasGamesLinkToken = $pdo->query("SHOW COLUMNS FROM users LIKE 'games_link_token'")->fetch();
        if (!$hasGamesLinkToken) {
            $pdo->exec("ALTER TABLE users ADD COLUMN games_link_token VARCHAR(64) NULL AFTER games_tapas_synced_at, ADD INDEX idx_games_link_token (games_link_token)");
        }
        $hasGamesLinkExpires = $pdo->query("SHOW COLUMNS FROM users LIKE 'games_link_expires_at'")->fetch();
        if (!$hasGamesLinkExpires) {
            $pdo->exec("ALTER TABLE users ADD COLUMN games_link_expires_at DATETIME NULL AFTER games_link_token");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_users_games_link: " . $e->getMessage();
    }

    try {
        $hasLeagueSettings = $pdo->query("SHOW TABLES LIKE 'league_settings'")->fetch();
        if ($hasLeagueSettings) {
            $hasMaxTrades = $pdo->query("SHOW COLUMNS FROM league_settings LIKE 'max_trades'")->fetch();
            if (!$hasMaxTrades) {
                $pdo->exec("ALTER TABLE league_settings ADD COLUMN max_trades INT NOT NULL DEFAULT 3 AFTER cap_max");
            }

            $hasEdital = $pdo->query("SHOW COLUMNS FROM league_settings LIKE 'edital'")->fetch();
            if (!$hasEdital) {
                $pdo->exec("ALTER TABLE league_settings ADD COLUMN edital TEXT NULL AFTER max_trades");
            }

            $hasEditalFile = $pdo->query("SHOW COLUMNS FROM league_settings LIKE 'edital_file'")->fetch();
            if (!$hasEditalFile) {
                $pdo->exec("ALTER TABLE league_settings ADD COLUMN edital_file VARCHAR(255) NULL AFTER edital");
            }

            $pdo->exec("UPDATE league_settings SET max_trades = 3 WHERE max_trades IS NULL OR max_trades = 0");
            $pdo->exec("INSERT IGNORE INTO league_settings (league, cap_min, cap_max, max_trades) VALUES
                ('ELITE', 618, 648, 3),
                ('NEXT', 618, 648, 3),
                ('RISE', 618, 648, 3),
                ('ROOKIE', 618, 648, 3)");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_league_settings: " . $e->getMessage();
    }

    try {
        $hasSeasonsTable = $pdo->query("SHOW TABLES LIKE 'seasons'")->fetch();
        if ($hasSeasonsTable) {
            $hasSprintId = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'sprint_id'")->fetch();
            if (!$hasSprintId) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN sprint_id INT NULL AFTER id");
            }

            $hasSeasonNumber = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'season_number'")->fetch();
            if (!$hasSeasonNumber) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN season_number INT NOT NULL DEFAULT 1 AFTER league");
            }

            $hasStartDate = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'start_date'")->fetch();
            if (!$hasStartDate) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN start_date DATE NULL AFTER year");
            }

            $hasEndDate = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'end_date'")->fetch();
            if (!$hasEndDate) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN end_date DATE NULL AFTER start_date");
            }

            $hasStatusCol = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'status'")->fetch();
            if (!$hasStatusCol) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN status ENUM('draft','regular','playoffs','completed') DEFAULT 'draft' AFTER end_date");
            }

            $hasCurrentPhase = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'current_phase'")->fetch();
            if (!$hasCurrentPhase) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN current_phase VARCHAR(50) DEFAULT 'draft' AFTER status");
            }

            $hasUpdatedAt = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'updated_at'")->fetch();
            if (!$hasUpdatedAt) {
                $pdo->exec("ALTER TABLE seasons ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
            }

            // Garantir índices básicos
            $idxLeague = $pdo->query("SHOW INDEX FROM seasons WHERE Key_name = 'idx_season_league'")->fetch();
            if (!$idxLeague) {
                $pdo->exec("CREATE INDEX idx_season_league ON seasons(league)");
            }

            $idxStatus = $pdo->query("SHOW INDEX FROM seasons WHERE Key_name = 'idx_season_status'")->fetch();
            if (!$idxStatus) {
                $pdo->exec("CREATE INDEX idx_season_status ON seasons(status)");
            }

            $uniqueYearIdx = $pdo->query("SHOW INDEX FROM seasons WHERE Key_name = 'year' AND Non_unique = 0")->fetch();
            if ($uniqueYearIdx) {
                $pdo->exec("ALTER TABLE seasons DROP INDEX `year`");
            }

            // Garante associação entre temporadas existentes e uma edição
            $seasonsMissingSprint = $pdo->query("SELECT DISTINCT league FROM seasons WHERE sprint_id IS NULL OR sprint_id = 0")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($seasonsMissingSprint as $league) {
                $stmtSprint = $pdo->prepare("SELECT id FROM sprints WHERE league = ? ORDER BY id ASC LIMIT 1");
                $stmtSprint->execute([$league]);
                $sprintId = $stmtSprint->fetchColumn();

                if (!$sprintId) {
                    $stmtInsertSprint = $pdo->prepare("INSERT INTO sprints (league, sprint_number, start_date, status) VALUES (?, 1, CURDATE(), 'active')");
                    $stmtInsertSprint->execute([$league]);
                    $sprintId = $pdo->lastInsertId();
                }

                $stmtUpdateSeason = $pdo->prepare("UPDATE seasons SET sprint_id = ? WHERE (sprint_id IS NULL OR sprint_id = 0) AND league = ?");
                $stmtUpdateSeason->execute([$sprintId, $league]);
            }

            // Tornar sprint_id obrigatório após preenchimento
            $pdo->exec("ALTER TABLE seasons MODIFY sprint_id INT NOT NULL");

            // Foreign key sprint
            $hasSprintFk = $pdo->prepare("
                SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'seasons'
                  AND COLUMN_NAME = 'sprint_id'
                  AND REFERENCED_TABLE_NAME = 'sprints'
            ");
            $hasSprintFk->execute();
            if (!$hasSprintFk->fetch()) {
                $pdo->exec("ALTER TABLE seasons ADD CONSTRAINT fk_season_sprint FOREIGN KEY (sprint_id) REFERENCES sprints(id) ON DELETE CASCADE");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_seasons: " . $e->getMessage();
    }

    try {
        $hasPicksTable = $pdo->query("SHOW TABLES LIKE 'picks'")->fetch();
        if ($hasPicksTable) {
            $hasSeasonId = $pdo->query("SHOW COLUMNS FROM picks LIKE 'season_id'")->fetch();
            if (!$hasSeasonId) {
                $pdo->exec("ALTER TABLE picks ADD COLUMN season_id INT NULL AFTER round");
            }

            $hasAutoGenerated = $pdo->query("SHOW COLUMNS FROM picks LIKE 'auto_generated'")->fetch();
            if (!$hasAutoGenerated) {
                $pdo->exec("ALTER TABLE picks ADD COLUMN auto_generated TINYINT(1) NOT NULL DEFAULT 0 AFTER season_id");
            }

            $hasLastOwner = $pdo->query("SHOW COLUMNS FROM picks LIKE 'last_owner_team_id'")->fetch();
            if (!$hasLastOwner) {
                $pdo->exec("ALTER TABLE picks ADD COLUMN last_owner_team_id INT NULL AFTER auto_generated");
                try {
                    $pdo->exec("ALTER TABLE picks ADD CONSTRAINT fk_pick_last_owner_team FOREIGN KEY (last_owner_team_id) REFERENCES teams(id) ON DELETE SET NULL");
                } catch (PDOException $e) {
                    $errors[] = "fk_pick_last_owner_team: " . $e->getMessage();
                }
                try {
                    $pdo->exec("UPDATE picks SET last_owner_team_id = team_id WHERE last_owner_team_id IS NULL");
                } catch (PDOException $e) {
                    $errors[] = "init_last_owner_team: " . $e->getMessage();
                }
            }

            $idxPickSeason = $pdo->query("SHOW INDEX FROM picks WHERE Key_name = 'idx_pick_season'")->fetch();
            if (!$idxPickSeason) {
                $pdo->exec("CREATE INDEX idx_pick_season ON picks(season_id)");
            }

            // Consolidar duplicatas de picks para garantir que cada combinação exista apenas uma vez
            $dupStmt = $pdo->query("SELECT original_team_id, season_year, round
                FROM picks
                GROUP BY original_team_id, season_year, round
                HAVING COUNT(*) > 1");
            $duplicates = $dupStmt ? $dupStmt->fetchAll(PDO::FETCH_ASSOC) : [];

            if (!empty($duplicates)) {
                $stmtDupRows = $pdo->prepare("SELECT id, team_id, auto_generated, season_id, notes
                    FROM picks
                    WHERE original_team_id = ? AND season_year = ? AND round = ?
                    ORDER BY auto_generated ASC, id DESC");
                $stmtUpdatePick = $pdo->prepare("UPDATE picks SET team_id = ?, auto_generated = ?, season_id = ?, notes = ? WHERE id = ?");
                $stmtDeletePick = $pdo->prepare("DELETE FROM picks WHERE id = ?");

                foreach ($duplicates as $dup) {
                    $stmtDupRows->execute([$dup['original_team_id'], $dup['season_year'], $dup['round']]);
                    $rows = $stmtDupRows->fetchAll(PDO::FETCH_ASSOC);
                    if (count($rows) <= 1) {
                        continue;
                    }

                    $chosen = $rows[0]; // Prioriza registros manuais (auto_generated = 0) mais recentes
                    $canonical = null;
                    foreach ($rows as $row) {
                        if ((int)($row['auto_generated'] ?? 0) === 1) {
                            $canonical = $row;
                            break;
                        }
                    }
                    if (!$canonical) {
                        $canonical = $rows[0];
                    }

                    if ($canonical['id'] !== $chosen['id']) {
                        $stmtUpdatePick->execute([
                            $chosen['team_id'],
                            $chosen['auto_generated'],
                            $chosen['season_id'],
                            $chosen['notes'],
                            $canonical['id']
                        ]);
                    }

                    foreach ($rows as $row) {
                        if ($row['id'] == $canonical['id']) {
                            continue;
                        }
                        $stmtDeletePick->execute([$row['id']]);
                    }
                }
            }

            // Garantir índice único correto para picks (considera time original)
            $stmtUniqPick = $pdo->prepare("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) as cols
                FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'picks'
                  AND INDEX_NAME = 'uniq_pick'");
            $stmtUniqPick->execute();
            $uniqPickCols = $stmtUniqPick->fetchColumn();
            $expectedCols = 'original_team_id,season_year,round';
            if ($uniqPickCols !== $expectedCols) {
                try {
                    $pdo->exec("ALTER TABLE picks DROP INDEX uniq_pick");
                } catch (PDOException $e) {
                    $errors[] = "drop_uniq_pick: " . $e->getMessage();
                }
                try {
                    $pdo->exec("ALTER TABLE picks ADD UNIQUE KEY uniq_pick (original_team_id, season_year, round)");
                } catch (PDOException $e) {
                    $errors[] = "create_uniq_pick: " . $e->getMessage();
                }
            }

            $stmtFk = $pdo->prepare("
                SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'picks'
                  AND COLUMN_NAME = 'season_id'
                  AND REFERENCED_TABLE_NAME = 'seasons'
            ");
            $stmtFk->execute();
            if (!$stmtFk->fetch()) {
                // Remove FK duplicado se existir com outro nome apontando para tabela antiga
                $pdo->exec("ALTER TABLE picks ADD CONSTRAINT fk_pick_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE SET NULL");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_picks: " . $e->getMessage();
    }

    try {
        $hasTeamsTable = $pdo->query("SHOW TABLES LIKE 'teams'")->fetch();
        if ($hasTeamsTable) {
            $hasCurrentCycle = $pdo->query("SHOW COLUMNS FROM teams LIKE 'current_cycle'")->fetch();
            if (!$hasCurrentCycle) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN current_cycle INT NOT NULL DEFAULT 1 AFTER league");
            }

            $hasPublicEnabled = $pdo->query("SHOW COLUMNS FROM teams LIKE 'public_enabled'")->fetch();
            if (!$hasPublicEnabled) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN public_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER photo_url");
            }

            $hasPublicSlug = $pdo->query("SHOW COLUMNS FROM teams LIKE 'public_slug'")->fetch();
            if (!$hasPublicSlug) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN public_slug VARCHAR(160) NULL AFTER public_enabled");
            }

            $hasPrimary = $pdo->query("SHOW COLUMNS FROM teams LIKE 'public_primary_color'")->fetch();
            if (!$hasPrimary) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN public_primary_color VARCHAR(7) NULL AFTER public_slug");
            }

            $hasSecondary = $pdo->query("SHOW COLUMNS FROM teams LIKE 'public_secondary_color'")->fetch();
            if (!$hasSecondary) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN public_secondary_color VARCHAR(7) NULL AFTER public_primary_color");
            }

            $hasModules = $pdo->query("SHOW COLUMNS FROM teams LIKE 'public_modules'")->fetch();
            if (!$hasModules) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN public_modules TEXT NULL AFTER public_secondary_color");
            }

            // Unique index for slug (best-effort; may fail if duplicates exist temporarily).
            try {
                $stmtIdx = $pdo->prepare("
                    SELECT 1
                    FROM information_schema.STATISTICS
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME = 'teams'
                      AND INDEX_NAME = 'uniq_teams_public_slug'
                    LIMIT 1
                ");
                $stmtIdx->execute();
                if (!$stmtIdx->fetchColumn()) {
                    $pdo->exec("ALTER TABLE teams ADD UNIQUE KEY uniq_teams_public_slug (public_slug)");
                }
            } catch (PDOException $e) {
                $errors[] = "ajuste_teams_public_slug_index: " . $e->getMessage();
            }

            // Populate missing slugs (keep them stable once set)
            try {
                $stmtMissing = $pdo->query("SELECT id, name, public_slug FROM teams WHERE public_slug IS NULL OR public_slug = ''");
                $missing = $stmtMissing ? $stmtMissing->fetchAll(PDO::FETCH_ASSOC) : [];
                if ($missing) {
                    $stmtExists = $pdo->prepare("SELECT id FROM teams WHERE public_slug = ? LIMIT 1");
                    $stmtUpdate = $pdo->prepare("UPDATE teams SET public_slug = ? WHERE id = ?");
                    foreach ($missing as $row) {
                        $base = $slugify((string)($row['name'] ?? ''));
                        if ($base === '') $base = 'time-' . (int)$row['id'];
                        $candidate = $base;
                        $i = 2;
                        while (true) {
                            $stmtExists->execute([$candidate]);
                            $foundId = $stmtExists->fetchColumn();
                            if (!$foundId || (int)$foundId === (int)$row['id']) break;
                            $candidate = $base . '-' . $i;
                            $i++;
                        }
                        $stmtUpdate->execute([$candidate, (int)$row['id']]);
                    }
                }
            } catch (PDOException $e) {
                $errors[] = "ajuste_teams_public_slug_populate: " . $e->getMessage();
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_teams: " . $e->getMessage();
    }

    try {
        $hasPlayersTable = $pdo->query("SHOW TABLES LIKE 'players'")->fetch();
        if ($hasPlayersTable) {
            $hasSeasonsInLeague = $pdo->query("SHOW COLUMNS FROM players LIKE 'seasons_in_league'")->fetch();
            if (!$hasSeasonsInLeague) {
                $pdo->exec("ALTER TABLE players ADD COLUMN seasons_in_league INT NOT NULL DEFAULT 0 AFTER age");
            }

            $hasSecondaryPosition = $pdo->query("SHOW COLUMNS FROM players LIKE 'secondary_position'")->fetch();
            if (!$hasSecondaryPosition) {
                $pdo->exec("ALTER TABLE players ADD COLUMN secondary_position VARCHAR(20) NULL AFTER position");
            }

            $hasNbaId = $pdo->query("SHOW COLUMNS FROM players LIKE 'nba_player_id'")->fetch();
            if (!$hasNbaId) {
                $pdo->exec("ALTER TABLE players ADD COLUMN nba_player_id BIGINT NULL AFTER name, ADD INDEX idx_players_nba_id (nba_player_id)");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_players: " . $e->getMessage();
    }

    try {
        $hasPlayersTable = $pdo->query("SHOW TABLES LIKE 'players'")->fetch();
        if ($hasPlayersTable) {
            $hasDraftRound = $pdo->query("SHOW COLUMNS FROM players LIKE 'draft_round'")->fetch();
            if (!$hasDraftRound) {
                $pdo->exec("ALTER TABLE players ADD COLUMN draft_round TINYINT NULL AFTER drafted_season_number");
                $pdo->exec("ALTER TABLE players ADD COLUMN draft_pick_position INT NULL AFTER draft_round");
                // Backfill: jogadores já em elenco antes deste sistema existir são tratados
                // como "ainda no time que os draftou" para fins de Cap Flex (decisão de produto).
                $pdo->exec("UPDATE players SET drafted_by_team_id = team_id WHERE drafted_by_team_id IS NULL");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_players_draft_salary: " . $e->getMessage();
    }

    // Marcador para migracoes de dados que so podem rodar uma vez.
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_flags (
            flag VARCHAR(64) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {
        $errors[] = "criar_app_flags: " . $e->getMessage();
    }

    // Jogadores vindos do DRAFT INICIAL nao sao calouros nem picks de draft: sao
    // atletas normais, e o salario deles segue a tabela por OVR ("O salario de todo
    // jogador e definido exclusivamente pelo overall", regulamento FBA Elite 15).
    //
    // O Draft Inicial gravava draft_round/draft_pick_position em todo mundo (o
    // "Voltar Pick" usava essas colunas). Como o motor de cap tratava quem tinha
    // draft_round como calouro, todo jogador pego da 2a rodada em diante caia na
    // rookie scale de 2a rodada e virava 2M — um 86 aparecia valendo 2M em vez de 16M.
    //
    // Aqui as colunas sao limpas SO para esses jogadores. O draft anual nao e tocado:
    // ele grava drafted_season_number, e a condicao abaixo exige que esteja vazio.
    // O "Voltar Pick" continua funcionando porque ja tem fallback por nome.
    try {
        $jaRodou = false;
        try {
            $st = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
            $st->execute(['initdraft_players_sem_rookie_scale']);
            $jaRodou = (bool)$st->fetchColumn();
        } catch (PDOException $e) { /* app_flags pode nao existir ainda */ }

        if (!$jaRodou) {
            $ajustados = 0;

            // 1) Caminho preciso: casa com a pool do Draft Inicial.
            if ($pdo->query("SHOW TABLES LIKE 'initdraft_pool'")->fetch()) {
                $upd = $pdo->prepare("
                    UPDATE players p
                    JOIN initdraft_pool ip
                      ON ip.drafted_by_team_id = p.drafted_by_team_id
                     AND ip.name = p.name
                     AND ip.draft_status = 'drafted'
                    SET p.draft_round = NULL, p.draft_pick_position = NULL
                    WHERE p.drafted_season_number IS NULL
                      AND (p.draft_round IS NOT NULL OR p.draft_pick_position IS NOT NULL)
                ");
                $upd->execute();
                $ajustados += $upd->rowCount();
            }

            // 2) Rede de seguranca: sobrou alguem com rodada de draft mas SEM a temporada do
            // draft registrada. Isso so acontece fora do draft anual (que sempre grava
            // drafted_season_number) — tipicamente o Draft Inicial, ou dados antigos cuja pool
            // ja foi limpa. Em qualquer um dos casos o sistema nao tem como saber se aquele
            // jogador esta na temporada de estreia dele, entao nao pode aplicar rookie scale:
            // limpar as colunas so torna explicito o que ja deveria acontecer (tabela por OVR).
            $upd2 = $pdo->prepare("
                UPDATE players
                SET draft_round = NULL, draft_pick_position = NULL
                WHERE drafted_season_number IS NULL
                  AND (draft_round IS NOT NULL OR draft_pick_position IS NOT NULL)
            ");
            $upd2->execute();
            $ajustados += $upd2->rowCount();

            $pdo->prepare("INSERT IGNORE INTO app_flags (flag) VALUES (?)")
                ->execute(['initdraft_players_sem_rookie_scale']);
            if ($ajustados > 0) {
                error_log("[migracao] draft inicial: {$ajustados} jogadores passaram a contar pelo OVR");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "initdraft_sem_rookie_scale: " . $e->getMessage();
    }

    // Cap Flex desligado na temporada corrente da ELITE.
    //
    // Decisao da liga: nesta temporada o teto e o de 205M puro, sem o acrescimo de
    // 8M por estrela. Em vez de fixar um numero aqui, a migracao le a temporada
    // ativa e libera a partir da SEGUINTE — assim vale seja qual for a numeracao
    // gravada no banco. Depois disso o admin manda no valor pelo painel; por isso o
    // COALESCE, que so preenche se ainda estiver vazio, e a flag, que garante uma
    // unica passada (se o admin limpar o campo de proposito, nao voltamos a mexer).
    try {
        $jaRodou = false;
        try {
            $st = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
            $st->execute(['elite_cap_flex_a_partir_da_proxima']);
            $jaRodou = (bool)$st->fetchColumn();
        } catch (PDOException $e) { /* app_flags pode nao existir ainda */ }

        if (!$jaRodou) {
            if (!$pdo->query("SHOW COLUMNS FROM league_settings LIKE 'cap_flex_a_partir_da_temporada'")->fetch()) {
                $pdo->exec("ALTER TABLE league_settings ADD COLUMN cap_flex_a_partir_da_temporada INT NULL");
            }

            $st = $pdo->prepare("SELECT season_number FROM seasons
                                 WHERE league = 'ELITE' AND (status IS NULL OR status <> 'completed')
                                 ORDER BY id DESC LIMIT 1");
            $st->execute();
            $atual = $st->fetchColumn();

            // Sem temporada aberta nao da pra saber a partir de quando liberar:
            // deixa pro painel e nao marca a flag, pra tentar de novo depois.
            if ($atual !== false && $atual !== null) {
                $liberaEm = (int)$atual + 1;
                $pdo->prepare("
                    INSERT INTO league_settings (league, cap_flex_a_partir_da_temporada)
                    VALUES ('ELITE', ?)
                    ON DUPLICATE KEY UPDATE cap_flex_a_partir_da_temporada =
                        COALESCE(cap_flex_a_partir_da_temporada, VALUES(cap_flex_a_partir_da_temporada))
                ")->execute([$liberaEm]);

                $pdo->prepare("INSERT IGNORE INTO app_flags (flag) VALUES (?)")
                    ->execute(['elite_cap_flex_a_partir_da_proxima']);
                error_log("[migracao] ELITE: cap flex liberado a partir da temporada {$liberaEm}");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "elite_cap_flex_temporada: " . $e->getMessage();
    }

    // Historico do ranking por edição. Ao fechar a edição a pontuacao corrente
    // e zerada; sem este congelamento a classificacao daquele ciclo se perdia.
    // Tambem e a base da variacao de posicao mostrada em rankings.php.
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ranking_snapshots (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            league      VARCHAR(20) NOT NULL,
            sprint_id   INT NULL,
            sprint_number INT NULL,
            team_id     INT NOT NULL,
            position    INT NOT NULL,
            points      INT NOT NULL DEFAULT 0,
            titles      INT NOT NULL DEFAULT 0,
            label       VARCHAR(120) NULL,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_sprint_team (sprint_id, team_id),
            KEY idx_liga_sprint (league, sprint_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {
        $errors[] = "criar_ranking_snapshots: " . $e->getMessage();
    }

    // Rascunho tatico do time: o que o GM ajusta no dia a dia em tatica.php.
    // Nao e vinculado a deadline — e o estado atual da equipe, que alimenta o
    // formulario de diretrizes na hora do envio oficial.
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS team_tactics (
            team_id              INT NOT NULL,
            starter_1_id         INT NULL,
            starter_2_id         INT NULL,
            starter_3_id         INT NULL,
            starter_4_id         INT NULL,
            starter_5_id         INT NULL,
            bench_1_id           INT NULL,
            bench_2_id           INT NULL,
            bench_3_id           INT NULL,
            gleague_1_id         INT NULL,
            gleague_2_id         INT NULL,
            pace                 VARCHAR(50) NULL,
            offensive_rebound    VARCHAR(50) NULL,
            offensive_aggression VARCHAR(50) NULL,
            defensive_focus      VARCHAR(50) NULL,
            defensive_rebound    VARCHAR(50) NULL,
            rotation_style       VARCHAR(50) NULL,
            game_style           VARCHAR(50) NULL,
            offense_style        VARCHAR(50) NULL,
            rotation_players     INT NULL,
            veteran_focus        INT NULL,
            technical_model      VARCHAR(60) NULL,
            playbook             TEXT NULL,
            notes                TEXT NULL,
            player_minutes       TEXT NULL,
            slot                 ENUM('regular','playoffs','outra') NOT NULL DEFAULT 'regular',
            updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (team_id, slot)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {
        $errors[] = "criar_team_tactics: " . $e->getMessage();
    }

    // A tabela nasceu com uma tatica por time; agora sao tres (regular,
    // playoffs e outra), entao a chave passa a incluir o slot.
    try {
        $temSlot = $pdo->query("SHOW COLUMNS FROM team_tactics LIKE 'slot'")->fetch();
        if (!$temSlot) {
            $pdo->exec("ALTER TABLE team_tactics
                        ADD COLUMN slot ENUM('regular','playoffs','outra') NOT NULL DEFAULT 'regular'");
            $pdo->exec("ALTER TABLE team_tactics DROP PRIMARY KEY, ADD PRIMARY KEY (team_id, slot)");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_team_tactics_slot: " . $e->getMessage();
    }

    // Estatisticas por jogador por temporada. Uma linha por jogador/temporada,
    // sobrescrita a cada atualizacao — o historico e a serie de temporadas.
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS player_season_stats (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            player_id     INT NOT NULL,
            season_id     INT NULL,
            season_number INT NULL,
            league        VARCHAR(20) NULL,
            team_id       INT NULL,
            games         INT NOT NULL DEFAULT 0,
            min_pg        DECIMAL(4,1) NOT NULL DEFAULT 0,
            pts_pg        DECIMAL(4,1) NOT NULL DEFAULT 0,
            reb_pg        DECIMAL(4,1) NOT NULL DEFAULT 0,
            ast_pg        DECIMAL(4,1) NOT NULL DEFAULT 0,
            stl_pg        DECIMAL(4,1) NOT NULL DEFAULT 0,
            blk_pg        DECIMAL(4,1) NOT NULL DEFAULT 0,
            source        ENUM('foto','manual') NOT NULL DEFAULT 'manual',
            updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_player_season (player_id, season_id),
            KEY idx_player (player_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {
        $errors[] = "criar_player_season_stats: " . $e->getMessage();
    }

    // Snapshot por temporada tambem guarda as letras de skill, para dar
    // comparacao de evolucao alem do OVR.
    try {
        $temLog = $pdo->query("SHOW TABLES LIKE 'player_season_log'")->fetch();
        if ($temLog) {
            $cols = ['skill_in','skill_mid','skill_3pt','skill_post_d','skill_per_d',
                     'skill_play','skill_reb','skill_athl','skill_iq','skill_pot'];
            foreach ($cols as $col) {
                $existe = $pdo->query("SHOW COLUMNS FROM player_season_log LIKE '{$col}'")->fetch();
                if (!$existe) {
                    $pdo->exec("ALTER TABLE player_season_log ADD COLUMN {$col} VARCHAR(3) NULL");
                }
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_player_season_log_skills: " . $e->getMessage();
    }

    // 'clonado': a temporada nova nasce com as estatisticas da anterior copiadas,
    // pra pagina de atualizar elenco nao comecar em branco. Marca essas linhas
    // como ainda-nao-revisadas nesta temporada, distintas de 'manual'/'foto'.
    try {
        $col = $pdo->query("SHOW COLUMNS FROM player_season_stats LIKE 'source'")->fetch(PDO::FETCH_ASSOC);
        if ($col && strpos((string)$col['Type'], "'clonado'") === false) {
            $pdo->exec("ALTER TABLE player_season_stats MODIFY source ENUM('foto','manual','clonado') NOT NULL DEFAULT 'manual'");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_player_season_stats_source_clonado: " . $e->getMessage();
    }

    // FG% da temporada, em percentual (57.3). NULL = não lançado: as temporadas
    // de antes desta coluna não têm o número. Ver statsFgPct().
    try {
        if ($pdo->query("SHOW TABLES LIKE 'player_season_stats'")->fetch()
            && !$pdo->query("SHOW COLUMNS FROM player_season_stats LIKE 'fg_pct'")->fetch()) {
            $pdo->exec("ALTER TABLE player_season_stats ADD COLUMN fg_pct DECIMAL(4,1) NULL AFTER blk_pg");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_player_season_stats_fg_pct: " . $e->getMessage();
    }

    // Altura do jogador no jogo, no formato americano: 6'5". Ver backend/altura.php.
    try {
        if ($pdo->query("SHOW TABLES LIKE 'players'")->fetch()
            && !$pdo->query("SHOW COLUMNS FROM players LIKE 'height'")->fetch()) {
            $pdo->exec("ALTER TABLE players ADD COLUMN height VARCHAR(8) NULL AFTER age");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_players_height: " . $e->getMessage();
    }

    try {
        $hasLeagueSettingsTable = $pdo->query("SHOW TABLES LIKE 'league_settings'")->fetch();
        if ($hasLeagueSettingsTable) {
            $hasCapMode = $pdo->query("SHOW COLUMNS FROM league_settings LIKE 'cap_mode'")->fetch();
            if (!$hasCapMode) {
                $pdo->exec("ALTER TABLE league_settings ADD COLUMN cap_mode ENUM('ovr_sum','salary') NOT NULL DEFAULT 'ovr_sum' AFTER cap_max");
            }

            // O salary cap da ELITE ficou visivel para todos por engano; segue em
            // avaliacao e so deve ser visto pelas paginas de preview (por link).
            // Roda uma unica vez: se o admin ligar 'salary' de novo, nao desliga.
            $st = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
            $st->execute(['cap_mode_elite_off_2026_07']);
            if (!$st->fetchColumn()) {
                $pdo->exec("UPDATE league_settings SET cap_mode = 'ovr_sum' WHERE league = 'ELITE'");
                $ins = $pdo->prepare("INSERT INTO app_flags (flag) VALUES (?)");
                $ins->execute(['cap_mode_elite_off_2026_07']);
            }

            // Avaliacao concluida: Salary Cap liberado no menu para a ELITE.
            // Roda uma unica vez: se o admin trocar para 'ovr_sum' depois, nao reverte.
            $st2 = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
            $st2->execute(['cap_mode_elite_on_2026_07']);
            if (!$st2->fetchColumn()) {
                $pdo->exec("UPDATE league_settings SET cap_mode = 'salary' WHERE league = 'ELITE'");
                $ins2 = $pdo->prepare("INSERT INTO app_flags (flag) VALUES (?)");
                $ins2->execute(['cap_mode_elite_on_2026_07']);
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_league_settings_cap_mode: " . $e->getMessage();
    }

    try {
        // seasons.status nasceu com os rotulos em portugues
        // ('planejamento','regular','playoffs','finalizado'), mas o codigo sempre
        // gravou 'draft' e 'completed'. Como o MariaDB trunca ENUM invalido em
        // silencio, quase toda temporada acabou com status vazio — o que faz
        // "temporada concluida" nunca ser de fato marcada como tal.
        // Aqui o ENUM passa a aceitar os dois conjuntos (mudanca aditiva, nao
        // mexe em linha nenhuma) e as linhas vazias sao classificadas: a mais
        // recente de cada liga fica 'regular', as anteriores 'completed'.
        $col = $pdo->query("SHOW COLUMNS FROM seasons LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        $tipo = strtolower((string)($col['Type'] ?? ''));
        if ($tipo !== '' && strpos($tipo, "'completed'") === false) {
            $pdo->exec("
                ALTER TABLE seasons MODIFY COLUMN status
                ENUM('planejamento','regular','playoffs','finalizado','draft','completed')
                NOT NULL DEFAULT 'draft'
            ");
        }

        $st3 = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
        $st3->execute(['seasons_status_backfill_2026_08']);
        if (!$st3->fetchColumn()) {
            // Vazio + é a temporada mais nova da liga  -> em andamento
            $pdo->exec("
                UPDATE seasons s
                JOIN (SELECT league, MAX(id) AS ultima FROM seasons GROUP BY league) u
                  ON u.league = s.league AND u.ultima = s.id
                SET s.status = 'regular'
                WHERE s.status = '' OR s.status IS NULL
            ");
            // Vazio + não é a mais nova -> já acabou
            $pdo->exec("UPDATE seasons SET status = 'completed' WHERE status = '' OR status IS NULL");
            $ins3 = $pdo->prepare("INSERT INTO app_flags (flag) VALUES (?)");
            $ins3->execute(['seasons_status_backfill_2026_08']);
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_seasons_status: " . $e->getMessage();
    }

    try {
        // seasons tinha UNIQUE(year, league), o que impedia dois sprints da
        // mesma liga de usarem o mesmo ano. Só que sprint é um ciclo novo e pode
        // recomeçar o calendário — então o ano se repete de propósito. A
        // identidade real de uma temporada é (sprint, número da temporada).
        $indices = [];
        foreach ($pdo->query("SHOW INDEX FROM seasons")->fetchAll(PDO::FETCH_ASSOC) as $ix) {
            $indices[$ix['Key_name'] ?? ''] = true;
        }

        if (!isset($indices['uniq_sprint_season'])) {
            // Antes de criar o índice novo, resolve duplicatas que porventura
            // existam (sprint + número repetidos) — senão o ALTER falha.
            $dups = $pdo->query("
                SELECT sprint_id, season_number, COUNT(*) c
                FROM seasons GROUP BY sprint_id, season_number HAVING c > 1
            ")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($dups)) {
                $pdo->exec("ALTER TABLE seasons ADD UNIQUE KEY uniq_sprint_season (sprint_id, season_number)");
            } else {
                $errors[] = 'ajuste_seasons_unique: ha temporadas duplicadas por (sprint, numero); indice nao criado';
            }
        }

        // Só derruba o antigo depois que o novo existe, pra nunca ficar sem
        // nenhuma proteção contra temporada duplicada.
        $indices = [];
        foreach ($pdo->query("SHOW INDEX FROM seasons")->fetchAll(PDO::FETCH_ASSOC) as $ix) {
            $indices[$ix['Key_name'] ?? ''] = true;
        }
        if (isset($indices['uniq_sprint_season']) && isset($indices['uniq_season_year_league'])) {
            $pdo->exec("ALTER TABLE seasons DROP INDEX uniq_season_year_league");
            // O ano continua sendo consultado com frequência; vira índice comum.
            if (!isset($indices['idx_season_year_league'])) {
                $pdo->exec("ALTER TABLE seasons ADD INDEX idx_season_year_league (year, league)");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_seasons_unique: " . $e->getMessage();
    }

    try {
        // Card de Tática no Admin: marcar o que já foi aplicado dentro do jogo
        // e conseguir mostrar em vermelho o que o time mexeu desde a virada da
        // temporada. O snapshot guarda a tática como ela estava na virada.
        $cols = [];
        foreach ($pdo->query("SHOW COLUMNS FROM team_tactics")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['Field']] = true;
        }
        if (!isset($cols['feito_no_jogo'])) {
            $pdo->exec("ALTER TABLE team_tactics ADD COLUMN feito_no_jogo TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!isset($cols['snapshot_json'])) {
            $pdo->exec("ALTER TABLE team_tactics ADD COLUMN snapshot_json TEXT NULL");
        }
        // O segundo retrato: a tática como estava no FIM DA TEMPORADA REGULAR,
        // tirado quando o admin salva a classificação. Enquanto os playoffs
        // rolam, é contra ele que a tela do admin compara — e o que difere é,
        // por definição, a tática de playoff. O snapshot_json continua sendo o
        // da virada de temporada, que responde outra pergunta.
        if (!isset($cols['snapshot_offs_json'])) {
            $pdo->exec("ALTER TABLE team_tactics ADD COLUMN snapshot_offs_json TEXT NULL");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_team_tactics_admin: " . $e->getMessage();
    }

    try {
        // league_sprint_config.max_seasons vinha sendo sobrescrito pra valores
        // errados em toda request (bug do ensureLeagueSprintDefaults, ja corrigido)
        // — corrige os valores atuais uma unica vez pros corretos. Roda so uma vez:
        // depois disso, o admin pode editar max_seasons livremente em Admin >
        // configuracoes da liga sem essa correcao mexer de novo.
        $st3 = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
        $st3->execute(['league_sprint_config_fix_2026_07']);
        if (!$st3->fetchColumn()) {
            $pdo->exec("
                INSERT INTO league_sprint_config (league, max_seasons) VALUES
                ('ELITE', 25), ('NEXT', 20), ('RISE', 15), ('ROOKIE', 15)
                ON DUPLICATE KEY UPDATE max_seasons = VALUES(max_seasons)
            ");
            $ins3 = $pdo->prepare("INSERT INTO app_flags (flag) VALUES (?)");
            $ins3->execute(['league_sprint_config_fix_2026_07']);
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_league_sprint_config_fix: " . $e->getMessage();
    }

    try {
        // Pedido do Marcos em 10/08/2026: a ROOKIE passa de 10 para 15
        // temporadas por edição, igualando a RISE. Roda uma vez só (app_flags),
        // então uma edição posterior em Admin não é desfeita por isto.
        $stR = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
        $stR->execute(['rookie_15_temporadas_2026_08']);
        if (!$stR->fetchColumn()) {
            $pdo->exec("INSERT INTO league_sprint_config (league, max_seasons) VALUES ('ROOKIE', 15)
                        ON DUPLICATE KEY UPDATE max_seasons = 15");
            $insR = $pdo->prepare("INSERT INTO app_flags (flag) VALUES (?)");
            $insR->execute(['rookie_15_temporadas_2026_08']);
        }
    } catch (PDOException $e) {
        $errors[] = "rookie_15_temporadas: " . $e->getMessage();
    }

    try {
        // Pedido do admin: limpa o escudo de todos os times uma única vez, pra
        // forçar todo mundo a subir um escudo novo. Roda uma vez só (via
        // app_flags) — depois disso, quem subir um escudo novo não tem esse
        // ajuste mexendo de novo.
        $st4 = $pdo->prepare("SELECT 1 FROM app_flags WHERE flag = ?");
        $st4->execute(['clear_team_logos_2026_07']);
        if (!$st4->fetchColumn()) {
            $pdo->exec("UPDATE teams SET photo_url = NULL");
            $ins4 = $pdo->prepare("INSERT INTO app_flags (flag) VALUES (?)");
            $ins4->execute(['clear_team_logos_2026_07']);
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_clear_team_logos: " . $e->getMessage();
    }

    try {
        $hasTradesTable = $pdo->query("SHOW TABLES LIKE 'trades'")->fetch();
        if ($hasTradesTable) {
            $hasFromTeamId = $pdo->query("SHOW COLUMNS FROM trades LIKE 'from_team_id'")->fetch();
            if (!$hasFromTeamId) {
                $hasTeamFrom = $pdo->query("SHOW COLUMNS FROM trades LIKE 'team_from'")->fetch();
                if ($hasTeamFrom) {
                    $pdo->exec("ALTER TABLE trades CHANGE COLUMN team_from from_team_id INT NOT NULL");
                } else {
                    $pdo->exec("ALTER TABLE trades ADD COLUMN from_team_id INT NOT NULL AFTER id");
                }
            }

            $hasToTeamId = $pdo->query("SHOW COLUMNS FROM trades LIKE 'to_team_id'")->fetch();
            if (!$hasToTeamId) {
                $hasTeamTo = $pdo->query("SHOW COLUMNS FROM trades LIKE 'team_to'")->fetch();
                if ($hasTeamTo) {
                    $pdo->exec("ALTER TABLE trades CHANGE COLUMN team_to to_team_id INT NOT NULL");
                } else {
                    $pdo->exec("ALTER TABLE trades ADD COLUMN to_team_id INT NOT NULL AFTER from_team_id");
                }
            }

            $hasStatus = $pdo->query("SHOW COLUMNS FROM trades LIKE 'status'")->fetch();
            if (!$hasStatus) {
                $pdo->exec("ALTER TABLE trades ADD COLUMN status ENUM('pending','accepted','rejected','cancelled','countered') DEFAULT 'pending' AFTER to_team_id");
            } else {
                $pdo->exec("ALTER TABLE trades MODIFY COLUMN status ENUM('pending','accepted','rejected','cancelled','countered') DEFAULT 'pending'");
            }

            $hasCreatedAt = $pdo->query("SHOW COLUMNS FROM trades LIKE 'created_at'")->fetch();
            if (!$hasCreatedAt) {
                $pdo->exec("ALTER TABLE trades ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER status");
            }

            $hasUpdatedAt = $pdo->query("SHOW COLUMNS FROM trades LIKE 'updated_at'")->fetch();
            if (!$hasUpdatedAt) {
                $pdo->exec("ALTER TABLE trades ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
            }

            $hasNotes = $pdo->query("SHOW COLUMNS FROM trades LIKE 'notes'")->fetch();
            if (!$hasNotes) {
                $pdo->exec("ALTER TABLE trades ADD COLUMN notes TEXT NULL AFTER updated_at");
            }

            $hasLeagueColumn = $pdo->query("SHOW COLUMNS FROM trades LIKE 'league'")->fetch();
            if (!$hasLeagueColumn) {
                $pdo->exec("ALTER TABLE trades ADD COLUMN league ENUM('ELITE','NEXT','RISE','ROOKIE') NULL AFTER to_team_id");
                try {
                    $pdo->exec("UPDATE trades t JOIN teams tf ON t.from_team_id = tf.id SET t.league = tf.league WHERE t.league IS NULL");
                } catch (PDOException $e) {
                    $errors[] = "populate_trade_league: " . $e->getMessage();
                }
                try {
                    $pdo->exec("ALTER TABLE trades MODIFY COLUMN league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL");
                } catch (PDOException $e) {
                    $errors[] = "enforce_trade_league_not_null: " . $e->getMessage();
                }
            }

            $hasResponseNotes = $pdo->query("SHOW COLUMNS FROM trades LIKE 'response_notes'")->fetch();
            if (!$hasResponseNotes) {
                $pdo->exec("ALTER TABLE trades ADD COLUMN response_notes TEXT NULL AFTER notes");
            }

            $idxFrom = $pdo->query("SHOW INDEX FROM trades WHERE Key_name = 'idx_trades_from_team'")->fetch();
            if (!$idxFrom) {
                $pdo->exec("CREATE INDEX idx_trades_from_team ON trades(from_team_id)");
            }

            $idxTo = $pdo->query("SHOW INDEX FROM trades WHERE Key_name = 'idx_trades_to_team'")->fetch();
            if (!$idxTo) {
                $pdo->exec("CREATE INDEX idx_trades_to_team ON trades(to_team_id)");
            }

            $idxStatus = $pdo->query("SHOW INDEX FROM trades WHERE Key_name = 'idx_trades_status'")->fetch();
            if (!$idxStatus) {
                $pdo->exec("CREATE INDEX idx_trades_status ON trades(status)");
            }
        }

        $hasTradeItems = $pdo->query("SHOW TABLES LIKE 'trade_items'")->fetch();
        if (!$hasTradeItems) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS trade_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                trade_id INT NOT NULL,
                player_id INT NULL,
                pick_id INT NULL,
                from_team TINYINT(1) DEFAULT 1,
                FOREIGN KEY (trade_id) REFERENCES trades(id) ON DELETE CASCADE,
                FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE,
                FOREIGN KEY (pick_id) REFERENCES picks(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        } else {
            $idxTradeItems = $pdo->query("SHOW INDEX FROM trade_items WHERE Key_name = 'idx_trade_items_trade'")->fetch();
            if (!$idxTradeItems) {
                $pdo->exec("CREATE INDEX idx_trade_items_trade ON trade_items(trade_id)");
            }

            $hasSwapRole = $pdo->query("SHOW COLUMNS FROM trade_items LIKE 'pick_swap_role'")->fetch();
            if (!$hasSwapRole) {
                $pdo->exec("ALTER TABLE trade_items ADD COLUMN pick_swap_role VARCHAR(2) NULL AFTER pick_id");
            }

            $hasSwapPair = $pdo->query("SHOW COLUMNS FROM trade_items LIKE 'pick_swap_pair_id'")->fetch();
            if (!$hasSwapPair) {
                $pdo->exec("ALTER TABLE trade_items ADD COLUMN pick_swap_pair_id INT NULL AFTER pick_swap_role");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_trades: " . $e->getMessage();
    }

    try {
        $hasStartYearColumn = $pdo->query("SHOW COLUMNS FROM sprints LIKE 'start_year'")->fetch();
        if (!$hasStartYearColumn) {
            $pdo->exec("ALTER TABLE sprints ADD COLUMN start_year INT NULL AFTER sprint_number");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_sprint_start_year: " . $e->getMessage();
    }

    try {
        $waitlistStatusColumn = $pdo->query("SHOW COLUMNS FROM waitlist_requests LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($waitlistStatusColumn && stripos($waitlistStatusColumn['Type'], "'accepted'") === false) {
            $pdo->exec("ALTER TABLE waitlist_requests MODIFY COLUMN status ENUM('pending','link_sent','accepted','registered','dismissed') NOT NULL DEFAULT 'pending'");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_waitlist_status_accepted: " . $e->getMessage();
    }

    try {
        $hasHofTableForUserId = $pdo->query("SHOW TABLES LIKE 'hall_of_fame'")->fetch();
        if ($hasHofTableForUserId) {
            $hasHofUserId = $pdo->query("SHOW COLUMNS FROM hall_of_fame LIKE 'user_id'")->fetch();
            if (!$hasHofUserId) {
                $pdo->exec("ALTER TABLE hall_of_fame ADD COLUMN user_id INT NULL AFTER team_id");
            }
        }
    } catch (Exception $e) {
        $errors[] = "ajuste_hof_user_id: " . $e->getMessage();
    }

    try {
        // Congela automaticamente o registro do Hall da Fama de um time quando ele
        // muda de liga (acesso/descenso): o registro da liga antiga vira "inativo"
        // (nome do time e do GM congelados no momento da mudança), e um novo registro
        // "ativo" passa a contar os títulos do zero na liga nova.
        $hasHofTable = $pdo->query("SHOW TABLES LIKE 'hall_of_fame'")->fetch();
        if ($hasHofTable) {
            $triggerExists = $pdo->query("
                SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_hof_freeze_on_league_change'
            ")->fetch();
            if (!$triggerExists) {
                $pdo->exec("
                    CREATE TRIGGER trg_hof_freeze_on_league_change
                    AFTER UPDATE ON teams
                    FOR EACH ROW
                    BEGIN
                        IF NEW.league <> OLD.league THEN
                            UPDATE hall_of_fame
                            SET is_active = 0,
                                team_name = CONCAT(OLD.city, ' ', OLD.name),
                                gm_name = (SELECT name FROM users WHERE id = OLD.user_id LIMIT 1)
                            WHERE team_id = OLD.id AND league = OLD.league AND is_active = 1;
                        END IF;
                    END
                ");
            }
        }
    } catch (Exception $e) {
        $errors[] = "ajuste_hof_freeze_trigger: " . $e->getMessage();
    }

    try {
        $hasDirectiveDeadlines = $pdo->query("SHOW TABLES LIKE 'directive_deadlines'")->fetch();
        if ($hasDirectiveDeadlines) {
            $deadlineColumn = $pdo->query("SHOW COLUMNS FROM directive_deadlines LIKE 'deadline_date'")->fetch(PDO::FETCH_ASSOC);
            if ($deadlineColumn && stripos($deadlineColumn['Type'], 'datetime') === false) {
                $pdo->exec("ALTER TABLE directive_deadlines MODIFY COLUMN deadline_date DATETIME NOT NULL");
            }
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_directive_deadline_datetime: " . $e->getMessage();
    }

    try {
        $hasPickIndex = $pdo->query("SHOW INDEX FROM picks WHERE Key_name = 'uniq_pick'")->fetch();
        if ($hasPickIndex) {
            $pdo->exec("ALTER TABLE picks DROP INDEX uniq_pick");
        }

        $hasSwapType = $pdo->query("SHOW COLUMNS FROM picks LIKE 'swap_type'")->fetch();
        if (!$hasSwapType) {
            $pdo->exec("ALTER TABLE picks ADD COLUMN swap_type VARCHAR(2) NULL AFTER notes");
        }

        $hasSwapPair = $pdo->query("SHOW COLUMNS FROM picks LIKE 'swap_pair_pick_id'")->fetch();
        if (!$hasSwapPair) {
            $pdo->exec("ALTER TABLE picks ADD COLUMN swap_pair_pick_id INT NULL AFTER swap_type");
        }

        $hasSwapLocked = $pdo->query("SHOW COLUMNS FROM picks LIKE 'swap_locked'")->fetch();
        if (!$hasSwapLocked) {
            $pdo->exec("ALTER TABLE picks ADD COLUMN swap_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER swap_pair_pick_id");
        }

        $hasSwapIndex = $pdo->query("SHOW INDEX FROM picks WHERE Key_name = 'idx_pick_swap_pair'")->fetch();
        if (!$hasSwapIndex) {
            $pdo->exec("CREATE INDEX idx_pick_swap_pair ON picks(swap_pair_pick_id)");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_drop_uniq_pick: " . $e->getMessage();
    }

    try {
        // Entradas manuais legadas do Hall da Fama ficaram sem liga definida (N/A);
        // todas essas são da ELITE.
        $hasHofTableForLeagueFix = $pdo->query("SHOW TABLES LIKE 'hall_of_fame'")->fetch();
        if ($hasHofTableForLeagueFix) {
            $pdo->exec("UPDATE hall_of_fame SET league = 'ELITE' WHERE league IS NULL OR league = '' OR league = 'N/A'");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_hof_league_na: " . $e->getMessage();
    }

    try {
        $hasAccentColor = $pdo->query("SHOW COLUMNS FROM users LIKE 'accent_color'")->fetch();
        if (!$hasAccentColor) {
            $pdo->exec("ALTER TABLE users ADD COLUMN accent_color VARCHAR(7) NULL AFTER photo_url");
        }
        $hasDashboardShortcuts = $pdo->query("SHOW COLUMNS FROM users LIKE 'dashboard_shortcuts'")->fetch();
        if (!$hasDashboardShortcuts) {
            $pdo->exec("ALTER TABLE users ADD COLUMN dashboard_shortcuts VARCHAR(255) NULL AFTER accent_color");
        }
        // Preferencias de notificacao: lista das chaves DESLIGADAS, separadas por
        // virgula. Guardar o que esta off (e nao o que esta on) faz com que todo
        // tipo novo ja nasca ligado pra quem ja tinha conta.
        $hasNotifPrefs = $pdo->query("SHOW COLUMNS FROM users LIKE 'notif_off'")->fetch();
        if (!$hasNotifPrefs) {
            $pdo->exec("ALTER TABLE users ADD COLUMN notif_off VARCHAR(255) NULL AFTER dashboard_shortcuts");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_users_appearance: " . $e->getMessage();
    }

    try {
        // Data de nascimento e cidade/estado do GM, em Minha Conta.
        //
        // As tres nascem NULL e continuam podendo ficar NULL: sao centenas de
        // contas ja abertas, e campo novo obrigatorio travaria o "Salvar
        // Perfil" de todo mundo que so quisesse trocar a foto.
        //
        // DATE e nao DATETIME de proposito: aniversario nao tem hora, e
        // guardar hora num campo assim e onde aparece o bug de fuso que faz o
        // aniversario andar um dia pra tras.
        $hasBirth = $pdo->query("SHOW COLUMNS FROM users LIKE 'birth_date'")->fetch();
        if (!$hasBirth) {
            $pdo->exec("ALTER TABLE users ADD COLUMN birth_date DATE NULL AFTER phone");
        }
        $hasCity = $pdo->query("SHOW COLUMNS FROM users LIKE 'city'")->fetch();
        if (!$hasCity) {
            $pdo->exec("ALTER TABLE users ADD COLUMN city VARCHAR(80) NULL AFTER birth_date");
        }
        // CHAR(2) porque guarda a sigla (SP, RJ...) e nao o nome por extenso:
        // "Sao Paulo" e "São Paulo" viram dois estados diferentes na hora de
        // contar quantos GMs tem em cada um.
        $hasState = $pdo->query("SHOW COLUMNS FROM users LIKE 'state'")->fetch();
        if (!$hasState) {
            $pdo->exec("ALTER TABLE users ADD COLUMN state CHAR(2) NULL AFTER city");
        }
        // Quem mora fora guarda state='EX' e o pais aqui. Coluna separada e
        // nao o pais enfiado no campo de cidade: assim da pra agrupar por
        // pais depois sem ter que adivinhar onde a cidade acaba.
        $hasCountry = $pdo->query("SHOW COLUMNS FROM users LIKE 'country'")->fetch();
        if (!$hasCountry) {
            $pdo->exec("ALTER TABLE users ADD COLUMN country VARCHAR(60) NULL AFTER state");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_users_perfil_pessoal: " . $e->getMessage();
    }

    try {
        $hasMultiTradeCycle = $pdo->query("SHOW COLUMNS FROM multi_trades LIKE 'cycle'")->fetch();
        if (!$hasMultiTradeCycle) {
            $pdo->exec("ALTER TABLE multi_trades ADD COLUMN cycle INT NULL AFTER league");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_multi_trades_cycle: " . $e->getMessage();
    }

    /* Dispensa passa a abrir e fechar por liga, como trade e free agency ja
       faziam. Nasce ABERTA (1) pra que ligar a chave nao mude o que estava
       valendo: quem dispensava ontem continua dispensando hoje. */
    try {
        $hasWaivers = $pdo->query("SHOW COLUMNS FROM league_settings LIKE 'waivers_enabled'")->fetch();
        if (!$hasWaivers) {
            $pdo->exec("ALTER TABLE league_settings
                        ADD COLUMN waivers_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER fa_enabled");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_league_settings_waivers_enabled: " . $e->getMessage();
    }

    // Tatica vira 3 taticas nomeadas com uma marcada como ativa (reforma do
    // fluxo de diretrizes: sem envio, o que esta ativo e o oficial).
    try {
        $hasIsActive = $pdo->query("SHOW COLUMNS FROM team_tactics LIKE 'is_active'")->fetch();
        if (!$hasIsActive) {
            $pdo->exec("ALTER TABLE team_tactics ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 0 AFTER slot");
            // Toda equipe ja tem ao menos um rascunho no slot 'regular' — vira a
            // ativa por padrao pra ninguem ficar sem tatica ativa apos a migracao.
            $pdo->exec("UPDATE team_tactics SET is_active = 1 WHERE slot = 'regular'");
        }
    } catch (PDOException $e) {
        $errors[] = "ajuste_team_tactics_is_active: " . $e->getMessage();
    }

    // Janela de edicao da tatica, controlada pelo admin por liga: corte diario
    // (ex: ate 17h) + override manual (abrir por X horas ou fechar na hora).
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS tactic_edit_windows (
            league             ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL PRIMARY KEY,
            daily_cutoff_time  TIME NOT NULL DEFAULT '17:00:00',
            manual_open_until  DATETIME NULL,
            manual_closed      TINYINT(1) NOT NULL DEFAULT 0,
            updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (['ELITE', 'NEXT', 'RISE', 'ROOKIE'] as $lg) {
            $pdo->prepare("INSERT IGNORE INTO tactic_edit_windows (league) VALUES (?)")->execute([$lg]);
        }
    } catch (PDOException $e) {
        $errors[] = "criar_tactic_edit_windows: " . $e->getMessage();
    }

    // Tatica salva sem nenhuma marcada como ativa.
    //
    // O is_active so era gravado pelo botao "ativar" explicito, entao quem
    // salvou e nunca clicou ali ficou com tudo em 0. A tela do GM disfarcava
    // (cai no slot 'regular' quando nao acha nenhuma), mas todo o resto do
    // sistema lia is_active=1 de verdade: o admin dizia "nenhuma tatica
    // ativa", as pendencias avisavam "voce nao tem tatica ativa", e o espelho
    // em team_directives nunca era atualizado.
    //
    // Corrigir cada leitor era enxugar gelo. Aqui o dado passa a dizer a
    // verdade: quem tem tatica salva ganha uma ativa. Prefere o 'regular';
    // sem ele, a mais recente. Roda uma vez — na segunda ja nao acha ninguem.
    try {
        $semAtiva = $pdo->query("
            SELECT tt.team_id, MAX(tt.slot = 'regular') AS tem_regular
            FROM team_tactics tt
            GROUP BY tt.team_id
            HAVING SUM(tt.is_active = 1) = 0
        ")->fetchAll(PDO::FETCH_ASSOC);

        $marcarRegular = $pdo->prepare("UPDATE team_tactics SET is_active = 1
                                        WHERE team_id = ? AND slot = 'regular'");
        $marcarUltima  = $pdo->prepare("UPDATE team_tactics SET is_active = 1
                                        WHERE team_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1");
        foreach ($semAtiva as $linha) {
            if ((int)$linha['tem_regular'] === 1) $marcarRegular->execute([(int)$linha['team_id']]);
            else                                  $marcarUltima->execute([(int)$linha['team_id']]);
        }
    } catch (PDOException $e) {
        $errors[] = "tatica_ativa_backfill: " . $e->getMessage();
    }

    // Telefone sem o codigo do pais.
    //
    // O bot marca a pessoa no grupo mandando o numero pro WhatsApp. Se faltar o
    // DDI, o WhatsApp le os digitos errado e nao acha ninguem — a mencao vira
    // texto solto. Era o caso de quem tinha 11 digitos comecando em 55: o
    // normalizeBrazilianPhone via o "55" e achava que ja era o pais, mas 55
    // tambem e o DDD de Santa Maria/RS, e 11 digitos no Brasil sao sempre
    // DDD + celular. A regra ja foi corrigida em backend/helpers.php; isto aqui
    // conserta o que ja estava gravado.
    //
    // So mexe onde a correcao e certa: acrescenta o 55 e confere se o resultado
    // passa em whatsappNumeroUsavel(). Numero que continua invalido depois
    // disso esta quebrado de outro jeito (DDD que nao existe, digito a mais,
    // celular sem o 9) e nao da pra adivinhar — fica como esta, marcado em
    // vermelho na Gestao pra alguem corrigir na mao. Chutar digito num numero
    // de telefone e pior que deixar quebrado: manda mensagem pra estranho.
    try {
        $temColuna = $pdo->query("SHOW COLUMNS FROM users LIKE 'phone'")->fetch();
        if ($temColuna) {
            $st = $pdo->query("SELECT id, phone FROM users WHERE phone IS NOT NULL AND phone <> ''");
            $upd = $pdo->prepare("UPDATE users SET phone = ? WHERE id = ?");
            $corrigidos = 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $atual = preg_replace('/\D+/', '', (string)$u['phone']);
                if ($atual === '' || strlen($atual) > 11) continue;   // ja tem pais
                if (whatsappNumeroUsavel($atual)['ok']) continue;      // ja serve

                $tentativa = '55' . $atual;
                $v = whatsappNumeroUsavel($tentativa);
                if ($v['ok'] && empty($v['motivo'])) {
                    $upd->execute([$tentativa, (int)$u['id']]);
                    $corrigidos++;
                }
            }
            if ($corrigidos > 0) error_log("[migracao] telefone_com_ddi: $corrigidos corrigido(s)");
        }
    } catch (Throwable $e) {
        $errors[] = "telefone_com_ddi: " . $e->getMessage();
    }

    // Circuito de draft: cada liga tem suas classes e sua roleta.
    //
    // As classes nasceram sem liga (eram uma lista so, usada na mao). Agora
    // cada uma pertence a uma liga, e a roleta daquela liga so sorteia as
    // dela. As 9 que ja existem ficam com league NULL de proposito: adivinhar
    // pelo nome ("Elite - Draft Class 2011" e ELITE, mas "1994" e o que?)
    // colocaria classe no bolo errado, e classe sorteada nao volta atras.
    // Elas aparecem em "sem liga" na tela pra alguem atribuir.
    try {
        if (!$pdo->query("SHOW TABLES LIKE 'draft_class_templates'")->fetch()) {
            // A tabela e criada sob demanda por api/admin.php; se ainda nao
            // existe, nao ha o que migrar.
        } else {
            if (!$pdo->query("SHOW COLUMNS FROM draft_class_templates LIKE 'league'")->fetch()) {
                $pdo->exec("ALTER TABLE draft_class_templates
                            ADD COLUMN league ENUM('ELITE','NEXT','RISE','ROOKIE') NULL AFTER name");
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS draft_class_sorteios (
                id INT AUTO_INCREMENT PRIMARY KEY,
                league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
                template_id INT NOT NULL,
                season_id INT NULL,
                season_year INT NULL,
                sorteado_por INT NULL,
                sorteado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                pool_aplicado_em DATETIME NULL,
                -- Classe sai uma vez so. O banco garante, nao a tela: sorteio
                -- que repete classe e sorteio que nao vale nada.
                UNIQUE KEY uk_dcs_template (template_id),
                INDEX idx_dcs_liga (league),
                CONSTRAINT fk_dcs_tpl FOREIGN KEY (template_id)
                    REFERENCES draft_class_templates(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    } catch (Throwable $e) {
        $errors[] = "draft_class_por_liga: " . $e->getMessage();
    }

    // Views do ranking do Admin > Temporadas. api/seasons.php sempre leu delas,
    // mas elas nunca existiram no banco — as tres acoes (ranking por liga,
    // ranking geral e historico de campeoes) morriam em "Erro interno do
    // servidor" e a tela mostrava so "Erro ao carregar ranking".
    try {
        $pdo->exec("CREATE OR REPLACE VIEW vw_league_ranking AS
            SELECT t.id                AS team_id,
                   t.city              AS city,
                   t.name              AS team_name,
                   t.league            AS league,
                   t.photo_url         AS photo_url,
                   COALESCE(p.total_points, 0)   AS total_points,
                   COALESCE(p.seasons_played, 0) AS seasons_played,
                   COALESCE(c.championships, 0)  AS championships,
                   COALESCE(r.runner_ups, 0)     AS runner_ups,
                   COALESCE(a.total_awards, 0)   AS total_awards
            FROM teams t
            LEFT JOIN (SELECT team_id, SUM(points) total_points, COUNT(DISTINCT season_id) seasons_played
                       FROM team_season_points GROUP BY team_id) p ON p.team_id = t.id
            LEFT JOIN (SELECT champion_team_id tid, COUNT(*) championships
                       FROM season_history WHERE champion_team_id IS NOT NULL GROUP BY champion_team_id) c ON c.tid = t.id
            LEFT JOIN (SELECT runner_up_team_id tid, COUNT(*) runner_ups
                       FROM season_history WHERE runner_up_team_id IS NOT NULL GROUP BY runner_up_team_id) r ON r.tid = t.id
            LEFT JOIN (SELECT team_id, COUNT(*) total_awards
                       FROM season_awards GROUP BY team_id) a ON a.team_id = t.id
            ORDER BY total_points DESC, championships DESC");

        // O ranking geral e a mesma leitura sem filtro de liga — a view por liga
        // ja carrega a coluna `league`, entao o WHERE fica com quem consulta.
        $pdo->exec("CREATE OR REPLACE VIEW vw_global_ranking AS
            SELECT * FROM vw_league_ranking");

        $pdo->exec("CREATE OR REPLACE VIEW vw_champions_history AS
            SELECT sh.id, sh.season_id, sh.league, sh.year, sh.season_number, sh.sprint_number,
                   sh.champion_team_id,
                   CONCAT(COALESCE(tc.city,''), ' ', COALESCE(tc.name,'')) AS champion_name,
                   tc.photo_url AS champion_photo,
                   sh.runner_up_team_id,
                   CONCAT(COALESCE(tr.city,''), ' ', COALESCE(tr.name,'')) AS runner_up_name,
                   tr.photo_url AS runner_up_photo,
                   sh.mvp_player, sh.dpoy_player, sh.mip_player, sh.sixth_man_player, sh.roy_player
            FROM season_history sh
            LEFT JOIN teams tc ON tc.id = sh.champion_team_id
            LEFT JOIN teams tr ON tr.id = sh.runner_up_team_id
            ORDER BY sh.year DESC, sh.season_number DESC");
    } catch (PDOException $e) {
        $errors[] = "criar_views_ranking: " . $e->getMessage();
    }

    // Fechamento agendado: as tres colunas de horario da league_settings.
    // O aplicador tambem sabe cria-las sozinho, mas aqui elas nascem no
    // deploy em vez de na primeira requisicao que precisar delas.
    try {
        require_once __DIR__ . '/agendamento_fechamento.php';
        agendaGarantirColunas($pdo);
        $executed[] = 'agenda_fechamento_colunas';
    } catch (Throwable $e) {
        $errors[] = 'agenda_fechamento_colunas: ' . $e->getMessage();
    }

    // Rascunho de troca (a mesa da Trade Machine guardada sem enviar). As
    // tabelas também nascem sozinhas no primeiro uso; aqui elas nascem no
    // deploy, antes de alguém clicar em Rascunho.
    try {
        require_once __DIR__ . '/trade_rascunhos.php';
        rascunhoGarantirTabelas($pdo);
    } catch (Throwable $e) {
        $errors[] = 'trade_rascunhos: ' . $e->getMessage();
    }

    return [
        'success' => count($errors) === 0,
        'executed' => $executed,
        'errors' => $errors,
        'timestamp' => date('Y-m-d H:i:s')
    ];
}

// Executar se chamado diretamente via CLI (nunca via web, para não expor
// schema/migrações a visitantes anônimos nem permitir re-execução sob demanda).
//
// O teste do arquivo é obrigatório: sem ele, QUALQUER script CLI que chegasse
// aqui via db.php -> ensureSchema() (o que acontece sempre que o throttle de
// 60s venceu) rodava as migrações e morria no exit() antes da própria tarefa.
// Era isso que matava cron/waivers.php e cron/draft-autopick.php em produção:
// rodando de hora em hora, o marcador estava sempre vencido, então os dois
// saíam pelo exit() e nunca resolviam nada.
$entrada = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if (php_sapi_name() === 'cli' && $entrada && $entrada === realpath(__FILE__)) {
    $result = runMigrations();
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}
