<?php
namespace Opencart\Admin\Model\Extension\Payneteasy\Payment;
class Payneteasy extends \Opencart\System\Engine\Model
{
    public function install(): void
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "payneteasy_payments` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`paynet_order_id` bigint(20) unsigned NOT NULL,
			`merchant_order_id` int(11) NOT NULL,
			`redirect_url` varchar(1024) DEFAULT NULL,
			`created` int(10) unsigned DEFAULT NULL,
			`amount` varchar(32) DEFAULT NULL,
			`currency` char(3) DEFAULT NULL,
			`hold` tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `merchant_order_id` (`merchant_order_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci
		");
    }

    public function uninstall(): void
    {
        $this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "payneteasy_payments`");
    }
}