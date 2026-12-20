<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
use Luracast\Restler\RestException;

require_once __DIR__.'/kreaeatsorders.class.php';

/**
 * Current-company Uber Eats evidence and local disputes.
 * @access protected
 * @class DolibarrApiAccess {@requires user}
 */
class KreaEatsApi extends DolibarrApi
{
    public function __construct()
    {
        global $db;
        $this->db = $db;
    }

    /**
     * List orders, including any later refunds.
     * @param string $date_from Inclusive first order date
     * @param string $date_to Inclusive last order date
     * @param string $platform uber_eats
     * @param string $has_refund Optional 1 or 0
     * @param string $dispute_status Optional dispute state
     * @param int $page Zero-based page
     * @param int $limit Records per page, 1 to 100
     * @return array
     * @url GET sales
     */
    public function sales($date_from = '', $date_to = '', $platform = 'uber_eats', $has_refund = '', $dispute_status = '', $page = 0, $limit = 50)
    {
        return $this->listing(true, $date_from, $date_to, $platform, $has_refund, $dispute_status, $page, $limit);
    }

    /**
     * List refund and adjustment movements by overlapping financial report period.
     * @param string $date_from Inclusive first report date
     * @param string $date_to Inclusive last report date
     * @param string $platform uber_eats
     * @param string $dispute_status Optional dispute state
     * @param int $page Zero-based page
     * @param int $limit Records per page, 1 to 100
     * @return array
     * @url GET refunds
     */
    public function refunds($date_from = '', $date_to = '', $platform = 'uber_eats', $dispute_status = '', $page = 0, $limit = 50)
    {
        return $this->listing(false, $date_from, $date_to, $platform, '', $dispute_status, $page, $limit);
    }

    /**
     * Read a sale or a standalone movement.
     * @param string $id Exact settlement:source_row
     * @param string $external_order_id Exact Uber order or workflow ID
     * @return array
     * @url GET sale
     */
    public function sale($id = '', $external_order_id = '')
    {
        return $this->run(static fn($orders) => $orders->detail($id, $external_order_id));
    }

    /**
     * Read the latest local state of an active refund.
     * @param string $refund_id Exact settlement:source_row
     * @return array
     * @url GET dispute
     */
    public function dispute($refund_id)
    {
        return $this->run(static fn($orders) => $orders->dispute($refund_id));
    }

    /**
     * Preview or record a local dispute. Makes no provider request.
     * @param array $request_data Flat JSON body with explicit company, refund, status and preview flag
     * @return array
     * @url POST dispute
     */
    public function updateDispute($request_data = null)
    {
        return $this->run(static function ($orders) use ($request_data) {
            if (!is_array($request_data)) { throw new InvalidArgumentException(); }
            return $orders->update($request_data);
        });
    }

    private function listing($sales, $from, $to, $platform, $refund, $status, $page, $limit)
    {
        return $this->run(static function ($orders) use ($sales, $from, $to, $platform, $refund, $status, $page, $limit) {
            if ($platform !== 'uber_eats' || !in_array($refund, array('', '1', '0', 'true', 'false'), true)) {
                throw new InvalidArgumentException();
            }
            foreach (array($page, $limit) as $value) {
                if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $value)) {
                    throw new InvalidArgumentException();
                }
            }
            $filter = $refund === '' ? null : in_array($refund, array('1', 'true'), true);
            return $orders->page($sales, $from, $to, $filter, $status, (int) $page, (int) $limit);
        });
    }

    private function run(callable $operation)
    {
        global $conf;
        try {
            $entity = (int) ($conf->entity ?? 0);
            if (isset($_GET['entity_id']) && $_GET['entity_id'] !== (string) $entity) {
                throw new RuntimeException('KreaEatsForbidden');
            }
            $result = $operation(new KreaEatsOrders($this->db, DolibarrApiAccess::$user, $entity));
            array_walk_recursive($result, static function ($value) {
                if (is_string($value) && KreaEatsDispute::containsCredential($value)) {
                    throw new RuntimeException('KreaEatsInvalidReport');
                }
            });
            return $result;
        } catch (InvalidArgumentException $e) {
            throw new RestException(400, 'Invalid KreaEats request');
        } catch (Throwable $e) {
            [$code, $message] = match ($e->getMessage()) {
                'KreaEatsInvalidDate' => array(400, 'Invalid date'),
                'KreaEatsForbidden' => array(403, 'KreaEats permission denied'),
                'KreaEatsNotFound' => array(404, 'Active movement not found'),
                'KreaEatsAmbiguous' => array(409, 'Ambiguous Uber reference. Use the exact movement ID.'),
                'KreaEatsTargetChanged' => array(409, 'Dispute state or evidence changed. Review the current movement.'),
                default => array(503, 'KreaEats evidence unavailable'),
            };
            throw new RestException($code, $message);
        }
    }
}
