<?php

/*
 * Fail if line coverage in a clover report is below a minimum
 * Usage: php test/coverage-check.php build/clover.xml [min percent, default 100]
 * Exit codes: 0 ok, 1 below minimum (lists uncovered lines), 2 report not readable
 */

declare(strict_types=1);

$file = $argv[1] ?? 'build/clover.xml';
$min = (float)($argv[2] ?? 100);
$xml = is_file($file) ? simplexml_load_file($file) : false;
if ($xml === false) {
	fwrite(STDERR, "Cannot read clover report: $file\n");
	exit(2);
}
$metrics = $xml->project->metrics;
$total = (int)$metrics['statements'];
$covered = (int)$metrics['coveredstatements'];
$percent = $total > 0 ? $covered / $total * 100 : 100.0;
printf("Line coverage: %.2f%% (%d/%d), required: %.2f%%\n", $percent, $covered, $total, $min);
// integer compare, avoids 99.999... float issues at 100%
if ($covered * 100 >= $min * $total) {
	exit(0);
}
foreach ($xml->xpath('//file') ?: [] as $source_file) {
	$missing = [];
	foreach ($source_file->line as $line) {
		if ((string)$line['type'] === 'stmt' && (int)$line['count'] === 0) {
			$missing[] = (int)$line['num'];
		}
	}
	if ($missing !== []) {
		$name = (string)$source_file['name'];
		$cwd = getcwd() . DIRECTORY_SEPARATOR;
		if (strpos($name, $cwd) === 0) {
			$name = substr($name, strlen($cwd));
		}
		printf("  %s: %s\n", $name, implode(', ', $missing));
	}
}
exit(1);

// __END__
