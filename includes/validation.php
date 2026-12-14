<?php

declare(strict_types=1);
const MIN_PASSWORD_CHARACTERS = 8;

function ensure(bool $valid, string $message, ?string $field = null): void
{
    if (!$valid) {
        throw new InputError($message, field: $field);
    }
}
function string_value(mixed $v, int $max = 255, bool $required = true, ?string $field = null): ?string
{
    ensure(is_scalar($v) || $v === null, 'Invalid text field.', $field);
    $v = trim((string)$v);
    ensure(!$required || $v !== '', 'Complete all required fields.', $field);
    ensure(mb_strlen($v) <= $max, "Text exceeds the $max character limit.", $field);
    return $v === '' ? null : $v;
}
function id_value(mixed $v, bool $required = true, ?string $field = null): ?int
{
    if (!$required && ($v === null || $v === '')) {
        return null;
    }
    ensure(is_scalar($v) && filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 'Choose a valid record.', $field);
    return (int)$v;
}
function decimal_value(mixed $v, int $scale = 2, bool $positive = false, ?string $field = null): string
{
    ensure(is_scalar($v), 'Enter a decimal number.', $field);
    $v = trim((string)$v);
    ensure((bool)preg_match('/^\d{1,' . (18 - $scale) . '}(?:\.\d{1,' . $scale . '})?$/D', $v), 'Enter a non-negative number with up to ' . $scale . ' decimal places.', $field);
    ensure(!$positive || bccomp($v, '0', $scale) > 0, 'Quantity must be greater than zero.', $field);
    return bcadd($v, '0', $scale);
}
function date_value(mixed $v, ?string $field = null): string
{
    $v = string_value($v, 10, true, $field);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    ensure($date && $date->format('Y-m-d') === $v, 'Enter a valid calendar date.', $field);
    return $v;
}
function choice(mixed $v, array $allowed, ?string $field = null): string
{
    ensure(is_string($v) && in_array($v, $allowed, true), 'Choose a valid option.', $field);
    return $v;
}
function password_value(mixed $value): string
{
    ensure(is_string($value) && mb_strlen($value, 'UTF-8') >= MIN_PASSWORD_CHARACTERS, 'Use a password with at least ' . MIN_PASSWORD_CHARACTERS . ' characters.');
    ensure(mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0"), 'The password contains an invalid character.');
    return $value;
}
function active_ref(string $table, mixed $id, bool $required = true, mixed $retainedId = null, ?string $field = null): ?int
{
    $id = id_value($id, $required, $field);
    if ($id === null || $id === (int)$retainedId) {
        return $id;
    }
    $status = match ($table) {
        'projects' => " AND status IN ('PLANNED','ACTIVE')",'units','roles' => '',default => ' AND is_active=1'
    };
    ensure((bool)scalar("SELECT id FROM $table WHERE id=?$status",[$id]),'Choose an active record.', $field);
    return $id;
}
