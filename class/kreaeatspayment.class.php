<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Versioned Uber payment profile. All totals use signed integer cents. */
class KreaEatsPayment
{
    const PROFILE = 'uber-payment-eur-v1';
    const COLUMNS = array(
        'Order ID',
        'Workflow ID',
        'Store Name',
        'External Store ID',
        'Store UUID',
        'Shop ID',
        'Order Date',
        'Order Accept Time',
        'Order Completion time',
        'Dining Mode',
        'Payment Mode',
        'Order Channel',
        'Customer Uber-Membership Status',
        'Currency Code',
        'Sales (excl. VAT)',
        'VAT1 on Sales',
        'VAT2 on Sales',
        'VAT3 on Sales',
        'Sales (incl. VAT)',
        'Chargeback Amount (excl. VAT)',
        'VAT 1 on order error adjustments',
        'VAT 2 on order error adjustments',
        'VAT 3 on order error adjustments',
        'Chargeback Amount (incl. VAT)',
        'Offers on items (excl. VAT)',
        'VAT 1 on offers on items',
        'VAT 2 on offers on items',
        'VAT 3 on offers on items',
        'Offers on items (incl. VAT)',
        'Offer Redemption Fee',
        'VAT On Offer Redemption Fee',
        'Marketing Adjustment (incl. VAT)',
        'Meal Voucher',
        'Meal Voucher provider',
        'Price Adjustments (excl. VAT)',
        'VAT on Price Adjustments',
        'Price Adjustments (incl. VAT)',
        'Delivery Fee (excl VAT)',
        'VAT1 on Delivery Fee',
        'VAT2 on Delivery Fee',
        'VAT3 on Delivery Fee',
        'Delivery Fee (incl VAT)',
        'Pick and Pack Fee',
        'VAT On Pick And Pack Fee',
        'Bag Fee',
        'Delivery Offer Redemptions (excl. VAT)',
        'VAT on Delivery Offer Redemptions',
        'Delivery Offer Redemptions (incl. VAT)',
        'Total Order (incl VAT)',
        'Merchant to Customer Invoice Link',
        'Cost of Delivery (excl VAT)',
        'VAT on cost of delivery',
        'Cost of Delivery (incl VAT)',
        'Courier to Merchant Invoice Link',
        'Marketplace Fee before discount (excl VAT)',
        'Marketplace Fee discount (excl VAT)',
        'Marketplace Fee after discount (excl VAT)',
        'VAT on Marketplace fee after discount',
        'Marketplace Fee after discount (incl VAT)',
        'Uber to Merchant Invoice Link',
        'VAT Adjustment',
        'Profit on Delivery Fee',
        'Tips',
        'Container Deposit Fee',
        'Other payments description',
        'Other payments (incl VAT)',
        'Garnishment',
        'Total payout',
        'Payout Date',
        'Order Status',
        'Retailer Loyalty ID',
        'Payout reference ID',
    );

    public static function mapping($storeUuid)
    {
        return array('profile' => self::PROFILE, 'store_uuid' => $storeUuid);
    }

    public static function normalize(array $columns, array $rows, array $mapping)
    {
        // This observed provider rename leaves the VAT-inclusive accounting fields unchanged.
        $aliases = array('Offers on items (excl. tax)' => 'Offers on items (excl. VAT)');
        $names = array_map(static function ($column) use ($aliases) {
            $name = trim($column);
            return $aliases[$name] ?? $name;
        }, $columns);
        if (($mapping['profile'] ?? '') !== self::PROFILE || count($names) !== count(array_unique($names)) || array_diff(self::COLUMNS, $names) || array_diff($names, self::COLUMNS) || count($rows) > 10000) {
            throw new RuntimeException('KreaEatsUnknownSchema');
        }
        $groups = array();
        $seen = array();
        foreach ($rows as $index => $raw) {
            if (array_keys($raw) !== $columns || count(array_filter($raw, 'is_string')) !== count($raw)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $row = array_combine($names, array_values($raw));
            if (trim($row['Store UUID']) !== ($mapping['store_uuid'] ?? '') || trim($row['Currency Code']) !== 'EUR') {
                throw new RuntimeException('KreaEatsInvalidStore');
            }
            $amount = static function ($name) use ($row) {
                // Numeric fields must be present even when zero; empty is not zero.
                return KreaEatsReport::cents($row[$name]);
            };
            $payout = trim($row['Payout reference ID']);
            $order = trim($row['Order ID']);
            $workflow = trim($row['Workflow ID']);
            if (strlen($payout) > 190 || strlen($order) > 190 || preg_match('/[\x00-\x1f]/', $payout.$order.$workflow)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $fingerprint = hash('sha256', json_encode($raw, JSON_THROW_ON_ERROR));
            if (isset($seen[$fingerprint])) {
                throw new RuntimeException('KreaEatsDuplicateRow');
            }
            $seen[$fingerprint] = true;
            $components = array();
            foreach (array('Sales (incl. VAT)', 'Offers on items (incl. VAT)', 'Chargeback Amount (incl. VAT)', 'Price Adjustments (incl. VAT)', 'Bag Fee', 'Marketplace Fee after discount (incl VAT)', 'Offer Redemption Fee', 'VAT On Offer Redemption Fee', 'Marketing Adjustment (incl. VAT)', 'Other payments (incl VAT)') as $name) {
                $components[$name] = $amount($name);
            }
            $entry = array(
                'profile' => self::PROFILE, 'order_ref' => $order, 'workflow_id' => $workflow,
                'source_row' => $index + 1, 'raw' => $raw, 'components' => $components,
                'order_date' => self::providerDate($row['Order Date']),
                'payout_date' => self::providerDate($row['Payout Date']),
                'gross' => $amount('Total Order (incl VAT)'),
                'fees' => $amount('Marketplace Fee after discount (incl VAT)') + $amount('Offer Redemption Fee') + $amount('VAT On Offer Redemption Fee'),
                'adjustments' => $amount('Marketing Adjustment (incl. VAT)') + $amount('Other payments (incl VAT)'),
                'net' => $amount('Total payout')
            );
            // Additional provider components never disappear into a balancing plug.
            // A non-zero residual remains visible as a difference requiring investigation.
            $entry['difference'] = $entry['gross'] + $entry['fees'] + $entry['adjustments'] - $entry['net'];
            $key = hash('sha256', $payout);
            if (!isset($groups[$key])) {
                $groups[$key] = array('payout_ref'=>$payout, 'gross'=>0, 'fees'=>0, 'adjustments'=>0, 'net'=>0, 'rows'=>array());
            }
            foreach (array('gross', 'fees', 'adjustments', 'net') as $field) {
                $groups[$key][$field] += $entry[$field];
                if (abs($groups[$key][$field]) > 999999999999) { throw new RuntimeException('KreaEatsInvalidAmount'); }
            }
            $groups[$key]['rows'][] = $entry;
        }
        return array_values($groups);
    }

    private static function providerDate($value)
    {
        if (trim($value) === '') { return ''; }
        foreach (array('!n/j/y', '!Y-m-d') as $format) {
            $date = DateTimeImmutable::createFromFormat($format, trim($value));
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) {
                return $date->format('Y-m-d');
            }
        }
        throw new RuntimeException('KreaEatsInvalidDate');
    }
}
