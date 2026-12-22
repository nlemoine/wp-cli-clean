<?php

declare(strict_types=1);

use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
	->withPaths(
		[
			__DIR__ . '/src',
		]
	)
	// uncomment to reach your current PHP version
	->withPhpSets( php82: true )
	->withTypeCoverageLevel( 0 )
	->withDeadCodeLevel( 0 )
	->withCodeQualityLevel( 0 )
	->withSkip(
		[
			// `array_map( 'intval', $ids )` stays: WordPress standards want `intval( ... )` spaced out.
			FunctionFirstClassCallableRector::class,
		]
	);
