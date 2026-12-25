<?php

declare(strict_types=1);

/*
 * Fails when line coverage in a Clover report is below the floor.
 * Usage: php scripts/check-coverage.php <clover.xml> <floor percent>
 * The floor only goes up (keycloak-cluster TASK-043): raise it when coverage rises, never lower it to pass.
 * The same file is used in keycloak-php-client and symfony-keycloak-bundle.
 */

$arguments = is_array($_SERVER['argv'] ?? null) ? array_values($_SERVER['argv']) : [];
[, $report, $floor] = $arguments + [null, null, null];
if (!is_string($report) || !is_numeric($floor)) {
    fwrite(STDERR, "Usage: php scripts/check-coverage.php <clover.xml> <floor percent>\n");
    exit(2);
}

$xml = @simplexml_load_file($report);
$metrics = $xml === false ? null : $xml->project->metrics;
if ($metrics === null || (int) $metrics['statements'] === 0) {
    fwrite(STDERR, "No line metrics in {$report}; was a coverage driver (pcov or Xdebug) enabled?\n");
    exit(2);
}

$covered = (int) $metrics['coveredstatements'];
$total = (int) $metrics['statements'];
$percent = 100 * $covered / $total;
printf("Line coverage: %.2f%% (%d/%d), floor %.2f%%\n", $percent, $covered, $total, (float) $floor);

exit($percent + 1e-9 >= (float) $floor ? 0 : 1);
