<?php
/**
 * Migration 097 — merging duplicate assets.
 *
 * The duplicate is soft-deleted with merged_into_id pointing at the record
 * that was kept, so its old /inventory/{id} link, Snipe-IT label and asset
 * tag still lead to the kept record.
 */
return static function (PDO $pdo): void {
    $has = $pdo->query("SHOW COLUMNS FROM `assets` LIKE 'merged_into_id'")->fetch();
    if (!$has) {
        $pdo->exec("ALTER TABLE `assets` ADD COLUMN `merged_into_id` INT(10) UNSIGNED DEFAULT NULL AFTER `snipeit_id`");
    }
};
