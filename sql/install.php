<?php
/**
 * ComNpay pour PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.
 * It is also available at https://opensource.org/licenses/AFL-3.0
 *
 * @author    Bako Harry Rakotondratompo
 * @copyright 2026 Bako Harry Rakotondratompo
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

return [
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'comnpay_transaction` (
        `id_comnpay_transaction` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_shop` INT UNSIGNED NOT NULL DEFAULT 1,
        `id_cart` INT UNSIGNED NOT NULL,
        `id_customer` INT UNSIGNED NOT NULL,
        `id_order` INT UNSIGNED NULL,
        `type` VARCHAR(8) NOT NULL DEFAULT \'D\',
        `reference` VARCHAR(64) NOT NULL,
        `gateway_reference` VARCHAR(64) NULL,
        `environment` VARCHAR(16) NOT NULL,
        `amount` DECIMAL(20,6) NOT NULL,
        `authorized_amount` DECIMAL(20,6) NULL,
        `file_number` VARCHAR(64) NULL,
        `file_status` VARCHAR(16) NULL,
        `currency` CHAR(3) NOT NULL,
        `status` VARCHAR(16) NOT NULL,
        `date_add` DATETIME NOT NULL,
        `date_upd` DATETIME NOT NULL,
        PRIMARY KEY (`id_comnpay_transaction`),
        UNIQUE KEY `comnpay_transaction_reference` (`reference`),
        KEY `comnpay_transaction_cart` (`id_cart`),
        KEY `comnpay_transaction_order` (`id_order`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'comnpay_refund` (
        `id_comnpay_refund` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_comnpay_transaction` INT UNSIGNED NOT NULL,
        `id_order` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `request_key` VARCHAR(64) NOT NULL,
        `amount` DECIMAL(20,6) NOT NULL,
        `currency` CHAR(3) NOT NULL,
        `status` VARCHAR(16) NOT NULL,
        `reason` VARCHAR(32) NULL,
        `comment` VARCHAR(255) NULL,
        `response_code` VARCHAR(32) NULL,
        `message` VARCHAR(255) NULL,
        `gateway_reference` VARCHAR(64) NULL,
        `date_add` DATETIME NOT NULL,
        `date_upd` DATETIME NOT NULL,
        PRIMARY KEY (`id_comnpay_refund`),
        UNIQUE KEY `comnpay_refund_request` (`request_key`),
        KEY `comnpay_refund_transaction` (`id_comnpay_transaction`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'comnpay_installment` (
        `id_comnpay_installment` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_comnpay_transaction` INT UNSIGNED NOT NULL,
        `term` TINYINT UNSIGNED NOT NULL,
        `amount` DECIMAL(20,6) NOT NULL,
        `planned_date` DATETIME NULL,
        `transaction_date` DATETIME NULL,
        `status` VARCHAR(16) NOT NULL,
        `response_code` VARCHAR(32) NULL,
        `message` VARCHAR(255) NULL,
        `retries` INT UNSIGNED NOT NULL DEFAULT 0,
        `date_upd` DATETIME NOT NULL,
        PRIMARY KEY (`id_comnpay_installment`),
        UNIQUE KEY `comnpay_installment_term` (`id_comnpay_transaction`, `term`),
        KEY `comnpay_installment_status` (`status`, `planned_date`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'comnpay_alert` (
        `id_comnpay_alert` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `alert_key` VARCHAR(191) NOT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_comnpay_alert`),
        UNIQUE KEY `comnpay_alert_key` (`alert_key`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'comnpay_log` (
        `id_comnpay_log` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `level` VARCHAR(10) NOT NULL,
        `channel` VARCHAR(32) NOT NULL,
        `reference` VARCHAR(64) NULL,
        `message` VARCHAR(255) NOT NULL,
        `context` TEXT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_comnpay_log`),
        KEY `comnpay_log_reference` (`reference`),
        KEY `comnpay_log_date` (`date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',
];
