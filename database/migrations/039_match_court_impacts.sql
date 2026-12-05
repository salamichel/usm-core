-- Migration: Create Match Court Impacts
-- Description: Table locale mémorisant les terrains retirés aux entraînements lors de l'ajout/modification de matchs.

CREATE TABLE IF NOT EXISTS match_court_impacts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    match_id INT NOT NULL,
    training_id INT NOT NULL,
    courts_deducted TINYINT UNSIGNED NOT NULL DEFAULT 1,
    previous_statut VARCHAR(30) DEFAULT NULL,
    auto_cancelled TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_match_training (match_id, training_id),
    KEY idx_match_id (match_id),
    KEY idx_training_id (training_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
