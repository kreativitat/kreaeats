<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Local tracking of a provider event. No external submission or financial action. */
final class KreaEatsDispute
{
    // Show an unhandled movement first when one order has several refunds.
    public const STATES = array('none', 'pending', 'contested', 'lost', 'won');

    public static function state(int $entity, string $id, array $row = array()): array
    {
        $status = $row['dispute_status'] ?? 'none';
        return array(
            'entity_id'=>$entity, 'refund_id'=>$id, 'version'=>(int) ($row['revision'] ?? 0),
            'dispute_status'=>$status, 'contested'=>in_array($status, array('contested','won','lost'), true),
            'note'=>$row['note'] ?? null, 'external_dispute_id'=>$row['external_dispute_id'] ?? null,
            'contested_at'=>isset($row['contested_at']) ? str_replace(' ', 'T', $row['contested_at']).'Z' : null,
        );
    }

    public static function containsCredential(string $value): bool
    {
        return (bool) preg_match('/\bbearer\s+\S|(?:token|secret|password|api[_-]?key|authorization)["\x27]?\s*[:=]/i', $value);
    }

    private static function timestamp($value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/D', $value)) {
            throw new InvalidArgumentException();
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
            throw new InvalidArgumentException();
        }
        $utc = $date->setTimezone(new DateTimeZone('UTC'));
        if ((int) $utc->format('Y') < 1000 || (int) $utc->format('Y') > 9999) {
            throw new InvalidArgumentException();
        }
        return $utc->format('Y-m-d\TH:i:s\Z');
    }

    public static function validate(array $body, int $entity): void
    {
        $fields = array('entity_id','refund_id','preview','confirm','dispute_status','note','contested_at','external_dispute_id','expected_hash');
        if (($body['entity_id'] ?? null) !== $entity) { throw new RuntimeException('KreaEatsForbidden'); }
        if (array_diff(array_keys($body), $fields) || !is_string($body['refund_id'] ?? null)
            || !is_bool($body['preview'] ?? null) || !is_bool($body['confirm'] ?? false)
            || !in_array($body['dispute_status'] ?? null, array_slice(self::STATES, 1), true)) {
            throw new InvalidArgumentException();
        }
        if (!$body['preview'] && (empty($body['confirm']) || !is_string($body['expected_hash'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $body['expected_hash']))) {
            throw new InvalidArgumentException();
        }
        foreach (array('note'=>1000, 'external_dispute_id'=>190) as $key=>$limit) {
            if (!array_key_exists($key, $body)) { continue; }
            $value = $body[$key];
            if (!is_string($value) || trim($value) === '' || self::containsCredential($value) || !preg_match('//u', $value)
                || preg_match('/[\x00-\x1f\x7f]/', $value) || preg_match_all('/./us', $value) > $limit) {
                throw new InvalidArgumentException();
            }
        }
        if (array_key_exists('contested_at', $body)) { self::timestamp($body['contested_at']); }
    }

    public static function plan(array $before, array $body): array
    {
        $status = $body['dispute_status'];
        if (($before['contested'] && $status === 'pending')
            || (in_array($before['dispute_status'], array('won','lost'), true) && $before['dispute_status'] !== $status)) {
            throw new RuntimeException('KreaEatsTargetChanged');
        }
        $after = $before;
        $after['dispute_status'] = $status;
        $after['contested'] = $status !== 'pending';
        foreach (array('note','external_dispute_id') as $key) {
            if (isset($body[$key])) { $after[$key] = $body[$key]; }
        }
        if (isset($body['contested_at'])) {
            if (!$after['contested']) { throw new InvalidArgumentException(); }
            $after['contested_at'] = self::timestamp($body['contested_at']);
        }
        if ($after !== $before) { $after['version']++; }
        return $after;
    }
}
