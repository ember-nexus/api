<?php

require_once __DIR__.'/CsFixer/ConstructorExceptionFactoriesLastFixer.php';

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__.'/../')
    ->exclude('var')
    ->exclude('tools/volumes')
    ->notPath('config/reference.php')
    // positional constructor arguments in its unit tests would break if the exception factories were moved to the end
    ->notPath('src/Service/AccessGrantingRelationGuardService.php')
;

return (new PhpCsFixer\Config())
    ->registerCustomFixers([new App\Tests\CsFixer\ConstructorExceptionFactoriesLastFixer()])
    ->setParallelConfig(PhpCsFixer\Runner\Parallel\ParallelConfigFactory::detect())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'phpdoc_to_comment' => false,
        'declare_strict_types' => true,
        'global_namespace_import' => [
            'import_classes' => true,
            'import_constants' => true,
            'import_functions' => true
        ],
        'no_unneeded_control_parentheses' => [
            'statements' => ['break', 'clone', 'continue', 'echo_print', 'others', 'return', 'switch_case', 'yield', 'yield_from']
        ],
        'self_accessor' => true,
        'EmberNexus/constructor_exception_factories_last' => true,
    ])
    ->setFinder($finder)
;
