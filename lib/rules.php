<?php
declare(strict_types=1);

/**
 * Turns the facts the AI extracted into a tag. Order of checks:
 * 6-day week -> title -> experience -> location.
 * Returns [tag, reasons[]]; tag is best_fit | close_fit | maybe_fit | not_fit | not_job.
 */
function tag_job(array $j, array $p): array
{
    if (empty($j['is_job'])) return ['not_job', ['Not a job opening']];
    $r = [];

    // Working days (strict)
    $days = (string) ($j['working_days'] ?? 'unknown');
    if ($days === '6') return ['not_fit', ['✗ 6-day work week']];
    $r[] = $days === '5' ? '✓ 5-day week' : '? working days not stated';

    // Title
    $title = (string) ($j['title_match'] ?? 'unrelated');
    $role = trim((string) ($j['role'] ?? '')) ?: 'role';
    if ($title === 'unrelated') return ['not_fit', ["✗ title \"$role\" is not a match"]];
    $r[] = ($title === 'exact' ? '✓' : '~') . " title \"$role\"" . ($title === 'related' ? ' (related)' : '');

    // Experience
    $min = isset($j['exp_min']) && is_numeric($j['exp_min']) ? (float) $j['exp_min'] : null;
    $max = isset($j['exp_max']) && is_numeric($j['exp_max']) ? (float) $j['exp_max'] : null;
    if ($min === null && $max === null) {
        $exp = 'unknown';
        $r[] = '? experience not stated';
    } else {
        $lo = $min ?? 0.0;
        $hi = $max ?? 99.0;
        $label = $max === null ? rtrim(rtrim(number_format($lo, 1), '0'), '.') . '+ yrs'
            : rtrim(rtrim(number_format($lo, 1), '0'), '.') . '–' . rtrim(rtrim(number_format($hi, 1), '0'), '.') . ' yrs';
        $t = (float) $p['exp_tolerance'];
        if ($lo <= $p['exp_high'] && $hi >= $p['exp_low']) {
            $exp = 'in';
            $r[] = "✓ $label";
        } elseif ($lo <= $p['exp_high'] + $t && $hi >= $p['exp_low'] - $t) {
            $exp = 'close';
            $r[] = "~ $label (close to your range)";
        } else {
            return ['not_fit', array_merge($r, ["✗ $label is far from your experience"])];
        }
    }

    // Location
    $loc = (string) ($j['location_class'] ?? 'unknown');
    $locText = trim((string) ($j['location_text'] ?? ''));
    if ($loc === 'other') return ['not_fit', array_merge($r, ['✗ location ' . ($locText ?: 'outside Delhi NCR')])];
    if ($loc === 'gurugram') $r[] = '✓ Gurugram';
    elseif ($loc === 'remote') $r[] = '✓ Remote';
    elseif ($loc === 'delhi_noida') $r[] = '~ ' . ($locText ?: 'Delhi / Noida');
    else {
        $loc = 'unknown';
        $r[] = '? location not stated';
    }

    if ($exp === 'unknown' || $loc === 'unknown') return ['maybe_fit', $r];
    if ($title === 'exact' && $exp === 'in' && ($loc === 'gurugram' || $loc === 'remote')) return ['best_fit', $r];
    return ['close_fit', $r];
}
