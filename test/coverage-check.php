<?php

/*
 * Fail if line or branch coverage in a clover report is below a minimum
 * Usage: php test/coverage-check.php build/clover.xml [min percent, default 100] [lines|branches, default lines]
 * Branch coverage needs a report from a run with --path-coverage (Xdebug), else there is no branch data
 * Exit codes: 0 ok, 1 below minimum (lists the uncovered lines or the files with uncovered branches),
 * 2 report not readable, no branch data or invalid type
 */

declare(strict_types=1);

$file = $argv[1] ?? 'build/clover.xml';
$min = (float)($argv[2] ?? 100);
$type = $argv[3] ?? 'lines';
if (!in_array($type, ['lines', 'branches'], true)) {
	fwrite(STDERR, "Invalid coverage type: $type (lines or branches)\n");
	exit(2);
}
$xml = is_file($file) ? simplexml_load_file($file) : false;
if ($xml === false) {
	fwrite(STDERR, "Cannot read clover report: $file\n");
	exit(2);
}
// lines: statements, branches: conditionals (only filled with --path-coverage)
[$total_key, $covered_key, $label] = $type === 'lines' ?
	['statements', 'coveredstatements', 'Line'] :
	['conditionals', 'coveredconditionals', 'Branch'];
$metrics = $xml->project->metrics;
$total = (int)$metrics[$total_key];
$covered = (int)$metrics[$covered_key];
if ($type === 'branches' && $total === 0) {
	fwrite(STDERR, "No branch data in $file: run PHPUnit with --path-coverage (Xdebug)\n");
	exit(2);
}
$percent = $total > 0 ? $covered / $total * 100 : 100.0;
printf("%s coverage: %.2f%% (%d/%d), required: %.2f%%\n", $label, $percent, $covered, $total, $min);
// integer compare, avoids 99.999... float issues at 100%
if ($covered * 100 >= $min * $total) {
	exit(0);
}
$cwd = getcwd() . DIRECTORY_SEPARATOR;
foreach ($xml->xpath('//file') ?: [] as $source_file) {
	$name = (string)$source_file['name'];
	if (strpos($name, $cwd) === 0) {
		$name = substr($name, strlen($cwd));
	}
	if ($type === 'branches') {
		// per file only: clover has no branch details per line
		$file_metrics = $source_file->metrics;
		$file_total = (int)$file_metrics['conditionals'];
		$file_covered = (int)$file_metrics['coveredconditionals'];
		if ($file_covered < $file_total) {
			printf("  %s: %d of %d branches not covered\n", $name, $file_total - $file_covered, $file_total);
		}
		continue;
	}
	$missing = [];
	foreach ($source_file->line as $line) {
		if ((string)$line['type'] === 'stmt' && (int)$line['count'] === 0) {
			$missing[] = (int)$line['num'];
		}
	}
	if ($missing !== []) {
		printf("  %s: %s\n", $name, implode(', ', $missing));
	}
}
exit(1);

// __END__
