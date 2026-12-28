<?php

return [
    'path' => 'toll-troll/annotations',
    'middleware' => ['web'],
    // Display-only titles keyed by exact bridge name; missing/blank titles use the name.
    'bridge_titles' => [],
    // Optional Blade view for the selected case's sources; receives $annotation and $sources.
    'sources_view' => null,

    // Null disables pruning; a positive integer expires snapshots by capture age.
    // The application must explicitly schedule model:prune for the Annotation model.
    'retention_days' => null,

    'analysis' => [
        'enabled' => false,
        // Null uses Laravel AI text defaults, independently of classification.
        // An explicit provider with a null model uses that provider's default model.
        'provider' => null,
        'model' => null,
        'min_reviewed' => 30,
        'min_disagreements' => 5,
        'min_disagreement_rate' => 0.1,
        // Analyze the most recently reviewed distinct contexts per policy revision.
        'max_cases' => 100,
    ],
];
