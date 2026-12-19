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
    private const FINANCING = 'Financing Payments';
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
        if (($mapping['profile'] ?? '') !== self::PROFILE || count($names) !== count(array_unique($names))
            || array_diff(self::COLUMNS, $names) || array_diff($names, self::COLUMNS, array(self::FINANCING))) {
            throw new RuntimeException('KreaEatsUnknownSchema');
        }
        if (count($rows) > 10000) { throw new RuntimeException('KreaEatsReportRowLimit'); }
        // Legacy adjustment-only rows omit currency. Require explicit EUR elsewhere
        // in this same store-owned export; order rows must always declare currency.
        $hasEur = false;
        foreach ($rows as $raw) {
            if (array_keys($raw) !== $columns || count(array_filter($raw, 'is_string')) !== count($raw)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $row = array_combine($names, array_values($raw));
            if (trim($row['Store UUID']) !== ($mapping['store_uuid'] ?? '') || !in_array(trim($row['Currency Code']), array('', 'EUR'), true)) {
                throw new RuntimeException('KreaEatsInvalidStore');
            }
            // This profile has no financing allocation. Never infer zero or offset a payout.
            if (isset($row[self::FINANCING]) && KreaEatsReport::cents($row[self::FINANCING]) !== 0) {
                throw new RuntimeException('KreaEatsUnknownSchema');
            }
            $hasEur = $hasEur || trim($row['Currency Code']) === 'EUR';
        }
        $groups = array();
        $seen = array();
        foreach ($rows as $index => $raw) {
            if (array_keys($raw) !== $columns || count(array_filter($raw, 'is_string')) !== count($raw)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $row = array_combine($names, array_values($raw));
            $emptyMarketing = $row['Marketing Adjustment (incl. VAT)'] === '' && trim($row['Order Status']) === 'Refund';
            $amount = static function ($name) use ($row, $emptyMarketing) {
                if ($name === 'Marketing Adjustment (incl. VAT)' && $emptyMarketing) { return 0; }
                // Numeric fields must be present even when zero; empty is not zero.
                return KreaEatsReport::cents($row[$name]);
            };
            $payout = trim($row['Payout reference ID']);
            $order = trim($row['Order ID']);
            $workflow = trim($row['Workflow ID']);
            if (strlen($payout) > 190 || strlen($order) > 190 || preg_match('/[\x00-\x1f]/', $payout.$order.$workflow)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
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
            // A blank optional marketing value is accepted only for an otherwise
            // fully balanced refund, never as a balancing adjustment.
            if ($emptyMarketing && ($entry['gross'] >= 0 || $entry['difference'] !== 0)) {
                throw new RuntimeException('KreaEatsInvalidAmount');
            }
            $adjustment = $order === '' && $workflow === '' && trim($row['Other payments description']) !== ''
                && $entry['gross'] === 0 && $entry['fees'] === 0;
            foreach ($components as $name=>$value) {
                if ($name !== 'Other payments (incl VAT)' && $value !== 0) { $adjustment = false; }
            }
            if (trim($row['Currency Code']) === '' && (!$hasEur || !$adjustment)) {
                throw new RuntimeException('KreaEatsInvalidStore');
            }
            // Formatting of a verified zero must not distinguish duplicate orders.
            unset($row[self::FINANCING]);
            $fingerprint = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            // Repeated anonymous fee lines are separate provider movements. Retain
            // their original positions and amounts; duplicate orders still fail.
            if (isset($seen[$fingerprint]) && !$adjustment) {
                throw new RuntimeException('KreaEatsDuplicateRow');
            }
            $seen[$fingerprint] = true;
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

    /** A payout can span exports. Reject repeated movements without merging evidence. */
    public static function assertContinuation(array $incoming, array $existing)
    {
        $identities = array();
        foreach ($existing as $entry) { $identities[self::movementIdentity($entry)] = true; }
        foreach ($incoming as $entry) {
            if (isset($identities[self::movementIdentity($entry)])) {
                throw new RuntimeException('KreaEatsPayoutAlreadyImported');
            }
        }
    }

    private static function movementIdentity(array $entry)
    {
        if (($entry['profile'] ?? '') !== self::PROFILE || !isset($entry['raw'])) {
            throw new RuntimeException('KreaEatsPayoutAlreadyImported');
        }
        if ($entry['order_ref'] !== '' || $entry['workflow_id'] !== '') {
            // A changed amount/date does not turn the same order event into a new sale.
            $identity = array($entry['order_ref'], $entry['workflow_id'], trim($entry['raw']['Order Status'] ?? ''));
        } else {
            $identity = array($entry['order_date'], $entry['payout_date'], $entry['gross'], $entry['fees'], $entry['adjustments'], $entry['net'], $entry['components'], trim($entry['raw']['Other payments description'] ?? ''));
        }
        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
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
