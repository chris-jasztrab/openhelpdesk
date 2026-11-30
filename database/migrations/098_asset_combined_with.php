<?php

/**
 * Combined assets (v2.248.0): an item (monitor, dock…) points at the asset it
 * is combined with. Scanning any item of the group in an audit audits them
 * all, and the group shares one assignment.
 */
return static function (PDO $pdo): void {
    $has = $pdo->query("SHOW COLUMNS FROM `assets` LIKE 'combined_with_id'")->fetch();
    if (!$has) {
        $pdo->exec("ALTER TABLE `assets` ADD COLUMN `combined_with_id` INT(10) UNSIGNED DEFAULT NULL AFTER `merged_into_id`, ADD KEY `idx_assets_combined_with` (`combined_with_id`)");
    }
};
