<?php

declare(strict_types=1);

// The compatibility files written for the php-code-coverage versions that each PHPUnit does not
// install: PHPUnit 11 installs php-code-coverage 11, PHPUnit 12 the 12 and PHPUnit 13 the 14, the
// versions CoverageApis tells apart. And the files for what only a later PHPUnit does or lacks: only
// PHPUnit 13 retries a test and has --disable-coverage-targeting. Neither the suite nor PHPStan can
// check them against the installed version, so the coverage gate, the mutation gate and the analysis
// leave them out.

$leftOut = [];
$leftOut[11] = ['src/Report/Compat/V12CoverageApi.php', 'src/Report/Compat/V14CoverageApi.php', 'src/Report/Compat/ObjectCoverageData.php', 'src/Report/ViewSourceAnalyser.php', 'src/PhpUnit/StartRetriedTestSubscriber.php', 'src/PhpUnit/FinishRetriedTestSubscriber.php', 'src/PhpUnit/CoverageTargetingOption.php'];
$leftOut[12] = ['src/Report/Compat/V11CoverageApi.php', 'src/Report/Compat/V11ViewFileAnalyser.php', 'src/Report/Compat/V14CoverageApi.php', 'src/PhpUnit/StartRetriedTestSubscriber.php', 'src/PhpUnit/FinishRetriedTestSubscriber.php', 'src/PhpUnit/CoverageTargetingOption.php'];
$leftOut[13] = ['src/Report/Compat/V11CoverageApi.php', 'src/Report/Compat/V11ViewFileAnalyser.php', 'src/Report/Compat/V12CoverageApi.php', 'src/Report/Compat/Coverage12AndOlder.php', 'src/PhpUnit/NoCoverageTargetingOption.php'];

return $leftOut;
