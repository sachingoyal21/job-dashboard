<?php
declare(strict_types=1);

function yrs(float $n): string
{
    return rtrim(rtrim(number_format($n, 1), '0'), '.');
}

/**
 * Turns the facts and match score from the AI into a tag, using one user's own rules.
 * Hard rejects first (6-day week, experience, location), then the match score.
 * Returns [tag, reasons[]]; tag is best_fit | close_fit | maybe_fit | not_fit | not_job.
 */
function tag_job(array $o, array $p): array
{
    if (empty($o['is_job'])) return ['not_job', ['Not a job opening']];
    $r = [];

    $days = (string) ($o['working_days'] ?? 'unknown');
    if ($days === '6' && !empty($p['reject_six_day'])) return ['not_fit', ['✗ 6-day work week']];
    if ($days === '5') $r[] = '✓ 5-day week';
    elseif ($days === '6') $r[] = '~ 6-day week';

    $lo = isset($o['exp_min']) && is_numeric($o['exp_min']) ? (float) $o['exp_min'] : null;
    $hi = isset($o['exp_max']) && is_numeric($o['exp_max']) ? (float) $o['exp_max'] : null;
    if ($lo === null && $hi === null) {
        $r[] = '? experience not stated';
    } else {
        $label = $hi === null ? yrs($lo ?? 0) . '+ yrs' : yrs($lo ?? 0) . '–' . yrs($hi) . ' yrs';
        if ($lo !== null && $lo > (float) $p['exp_max']) return ['not_fit', ["✗ asks $label, above your " . yrs((float) $p['exp_max']) . '-year limit']];
        if ($hi !== null && $hi < (float) $p['exp_min']) return ['not_fit', ["✗ asks $label, below your " . yrs((float) $p['exp_min']) . '-year minimum']];
        $r[] = "✓ $label";
    }

    $loc = (string) ($o['location_class'] ?? 'unknown');
    $locText = trim((string) ($o['location_text'] ?? ''));
    if ($loc === 'other') return ['not_fit', array_merge($r, ['✗ location ' . ($locText ?: 'outside your list')])];
    if ($loc === 'remote' && empty($p['remote_ok'])) return ['not_fit', array_merge($r, ['✗ remote role'])];
    if ($loc === 'preferred') $r[] = '✓ ' . ($locText ?: 'preferred location');
    elseif ($loc === 'remote') $r[] = '✓ Remote';
    elseif ($loc === 'acceptable') $r[] = '~ ' . ($locText ?: 'acceptable location');
    else {
        $loc = 'unknown';
        $r[] = '? location not stated';
    }

    $score = isset($o['match_score']) && is_numeric($o['match_score']) ? max(0, min(100, (int) $o['match_score'])) : 0;
    $min = (int) ($p['min_match'] ?? 50);
    if ($score < $min) {
        // Two different rejections: work the resume does not cover at all, and the right kind of work with too many gaps.
        $why = ($o['role_fit'] ?? '') === 'different' ? "✗ different kind of role (match $score%)" : "✗ match $score%, below your $min% bar";
        return ['not_fit', array_merge([$why], $r)];
    }
    array_unshift($r, "✓ match $score%");

    $thin = ($o['jd_detail'] ?? 'full') === 'thin';
    if ($thin) $r[] = '? short post, little detail to judge';
    if ($loc === 'unknown' || $thin) return ['maybe_fit', $r];
    if (($o['role_fit'] ?? '') === 'adjacent') $r[] = '~ different title, skills transfer';
    if ($score >= (int) ($p['best_match'] ?? 70) && ($loc === 'preferred' || $loc === 'remote')) return ['best_fit', $r];
    return ['close_fit', $r];
}
