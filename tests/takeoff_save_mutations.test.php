<?php

declare(strict_types=1);

// Exercise the actual save_state merge between the row read and the write.
// The fixture supplies the locked row so this test needs no database.
$source = file_get_contents(__DIR__ . '/../api/takeoff.php');
function source_between(string $source, string $start, string $end): string
{
    $from = strpos($source, $start);
    $to = $from === false ? false : strpos($source, $end, $from);
    if ($from === false || $to === false) {
        throw new RuntimeException('Cannot locate save_state test boundary: ' . $start);
    }
    return substr($source, $from, $to - $from);
}

$source = str_replace("\r\n", "\n", $source);
eval(source_between($source, 'class TakeoffObjectConflict', "\ntry {\n    // Production runtime credentials"));
$merge = source_between($source, '$isPartialKeepalive =', '$layers = $snapshot[\'layers\'];');

function save_mutations(array $currentSnapshot, array $input, int $currentRevision = 0): array
{
    global $merge;
    $layers = $input['layers'] ?? [];
    $markers = $input['markers'] ?? [];
    $segments = $input['segments'] ?? [];
    $summary = $input['summary'] ?? [];
    $dirtyPages = $input['dirty_page_numbers'] ?? [];
    $dirtyObjectIds = $input['dirty_object_ids'] ?? [];
    $deletedObjectIds = $input['deleted_object_ids'] ?? [];
    $deletedLayerIds = $input['deleted_layer_ids'] ?? [];
    $objectBaseVersions = $input['object_base_versions'] ?? [];
    eval($merge);
    return $snapshot;
}

function expect_same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
    }
}

$baseLayer = ['client_uid' => 'base', 'name' => 'Base'];
$remoteLayer = ['client_uid' => 'remote', 'name' => 'Added by A'];
$x = ['client_uid' => 'X', 'layer_client_uid' => 'base', 'page_number' => 1, 'x' => 10, 'y' => 10, 'updated_at' => 'v1'];
$y = ['client_uid' => 'Y', 'layer_client_uid' => 'base', 'page_number' => 1, 'x' => 20, 'y' => 20, 'updated_at' => 'v2'];
$beforeA = ['layers' => [$baseLayer], 'markers' => [$x], 'segments' => [], 'summary' => []];
$deleteX = ['layers' => [$baseLayer, $remoteLayer], 'deleted_object_ids' => ['X'], 'object_base_versions' => ['X' => 'v1']];
$afterA = save_mutations($beforeA, $deleteX);
$staleSave = ['layers' => [$baseLayer], 'markers' => [$x, $y], 'dirty_page_numbers' => [1],
    'dirty_object_ids' => ['Y'], 'replace_layers' => 1];

$cases = [
    'stale object patch does not resurrect a deleted object' => function () use ($afterA, $staleSave): void {
        expect_same(['Y'], array_column(save_mutations($afterA, $staleSave)['markers'], 'client_uid'));
    },
    'stale object patch preserves a layer added by another session' => function () use ($afterA, $staleSave): void {
        $layers = array_column(save_mutations($afterA, $staleSave)['layers'], 'name', 'client_uid');
        expect_same('Added by A', $layers['remote'] ?? null);
    },
    'editing a deleted object conflicts' => function () use ($afterA, $baseLayer, $x): void {
        try {
            save_mutations($afterA, ['layers' => [$baseLayer], 'markers' => [array_replace($x, ['x' => 30, 'updated_at' => 'v2'])],
                'dirty_object_ids' => ['X'], 'object_base_versions' => ['X' => 'v1']]);
        } catch (TakeoffObjectConflict $conflict) {
            expect_same(['X'], array_column($conflict->conflicts, 'id'));
            return;
        }
        throw new RuntimeException('Editing X succeeded after its deletion');
    },
    'retrying deletion preserves the state' => function () use ($afterA, $deleteX): void {
        expect_same([], $afterA['markers']);
        $retried = save_mutations($afterA, $deleteX);
        expect_same($afterA['markers'], $retried['markers']);
        expect_same(array_column($afterA['layers'], 'name', 'client_uid'), array_column($retried['layers'], 'name', 'client_uid'));
        expect_same(array_column($afterA['layers'], 'quantity', 'client_uid'), array_column($retried['layers'], 'quantity', 'client_uid'));
    },
    'object-only addition to an empty page preserves the remote layer' => function () use ($afterA, $staleSave): void {
        unset($staleSave['dirty_page_numbers']);
        $saved = save_mutations($afterA, $staleSave);
        expect_same(['Y'], array_column($saved['markers'], 'client_uid'));
        expect_same('Added by A', array_column($saved['layers'], 'name', 'client_uid')['remote'] ?? null);
    },
    'legacy page save without object ids accepts a new marker' => function () use ($beforeA, $baseLayer, $y): void {
        $beforeA['markers'][] = array_replace($y, ['client_uid' => 'other-sheet', 'page_number' => 2]);
        $saved = save_mutations($beforeA, ['layers' => [$baseLayer], 'markers' => [$y], 'dirty_page_numbers' => [1]]);
        $pages = array_column($saved['markers'], 'page_number', 'client_uid');
        ksort($pages);
        expect_same(['X' => 1, 'Y' => 1, 'other-sheet' => 2], $pages);
    },
    'dirty layer IDs update only the named layer and preserve remote changes' => function () use ($afterA, $baseLayer, $remoteLayer, $y): void {
        $remoteMarker = array_replace($y, ['client_uid' => 'remote-marker', 'layer_client_uid' => 'remote']);
        $afterA['markers'][] = $remoteMarker;
        $saved = save_mutations($afterA, [
            'layers' => [
                array_replace($baseLayer, ['name' => 'Edited by B']),
                array_replace($remoteLayer, ['name' => 'Stale name']),
                ['client_uid' => 'unlisted', 'name' => 'Outside the patch'],
            ],
            'markers' => [$y],
            'dirty_object_ids' => ['Y'],
            'dirty_layer_ids' => ['base'],
            'replace_layers' => 1,
        ]);
        $names = array_column($saved['layers'], 'name', 'client_uid');
        ksort($names);
        expect_same(['base' => 'Edited by B', 'remote' => 'Added by A'], $names);
        expect_same(['remote-marker', 'Y'], array_column($saved['markers'], 'client_uid'));
    },
    'modern layer-only save ignores stale page geometry' => function () use ($afterA, $baseLayer, $x, $y): void {
        $afterA['markers'][] = $y;
        $saved = save_mutations($afterA, [
            'layers' => [array_replace($baseLayer, ['name' => 'Edited by B'])],
            'markers' => [$x],
            'dirty_page_numbers' => [1],
            'dirty_layer_ids' => ['base'],
            'replace_layers' => 1,
        ]);
        expect_same(['base' => 'Edited by B', 'remote' => 'Added by A'], array_column($saved['layers'], 'name', 'client_uid'));
        expect_same(['Y'], array_column($saved['markers'], 'client_uid'));
    },
    'stale edits cannot recreate a deleted layer' => function () use ($beforeA, $remoteLayer): void {
        $beforeA['layers'][] = $remoteLayer;
        $deleted = save_mutations($beforeA, ['dirty_layer_ids' => [], 'deleted_layer_ids' => ['remote']], 7);
        expect_same(['base'], array_column($deleted['layers'], 'client_uid'));
        try {
            $saved = save_mutations($deleted, [
                'dirty_layer_ids' => ['remote'],
                'layers' => [array_replace($remoteLayer, ['name' => 'Stale edit by B'])],
                'existing_layer_ids' => ['remote'],
            ], 8);
        } catch (TakeoffObjectConflict $conflict) {
            expect_same(['remote'], array_column($conflict->conflicts, 'id'));
            expect_same(['missing_layer'], array_column($conflict->conflicts, 'reason'));
            return;
        }
        throw new RuntimeException('Stale edit accepted; layers: ' . json_encode(array_column($saved['layers'], 'client_uid')));
    },
    'replacement rejects a stale expected revision' => function () use ($beforeA, $baseLayer): void {
        $replace = ['replace_layers' => 1, 'layers' => [$baseLayer], 'markers' => [], 'segments' => [], 'dirty_page_numbers' => [1]];
        try {
            save_mutations($beforeA, $replace + ['expected_revision' => 7], 8);
        } catch (TakeoffObjectConflict $conflict) {
            expect_same(['revision_mismatch'], array_column($conflict->conflicts, 'reason'));
            expect_same([8], array_column($conflict->conflicts, 'current'));
            return;
        }
        throw new RuntimeException('Replacement with expected revision 7 accepted against locked revision 8');
    },
    'replacement at the locked revision clears only the supplied empty page' => function () use ($beforeA, $baseLayer, $y): void {
        $beforeA['markers'][] = array_replace($y, ['page_number' => 2]);
        $segment = ['client_uid' => 'run-1', 'layer_client_uid' => 'base', 'page_number' => 1,
            'points_json' => [['x' => 0, 'y' => 0], ['x' => 100, 'y' => 0]]];
        $beforeA['segments'] = [$segment, array_replace($segment, ['client_uid' => 'run-2', 'page_number' => 2])];
        $saved = save_mutations($beforeA, [
            'replace_layers' => 1,
            'expected_revision' => 8,
            'dirty_page_numbers' => [1],
            'layers' => [$baseLayer],
            'markers' => [],
            'segments' => [],
        ], 8);
        expect_same(['Y'], array_column($saved['markers'], 'client_uid'));
        expect_same(['run-2'], array_column($saved['segments'], 'client_uid'));
    },
    'modern object batch with a missing destination layer is rejected atomically' => function () use ($afterA, $baseLayer, $y): void {
        $orphan = array_replace($y, ['client_uid' => 'orphan', 'layer_client_uid' => 'missing', 'x' => 40]);
        $committed = $afterA;
        try {
            $committed = save_mutations($committed, [
                'layers' => [array_replace($baseLayer, ['name' => 'Uncommitted edit'])],
                'markers' => [$y, $orphan],
                'dirty_layer_ids' => ['base'],
                'dirty_object_ids' => ['Y', 'orphan'],
            ]);
        } catch (TakeoffObjectConflict $conflict) {
            expect_same(['orphan'], array_column($conflict->conflicts, 'id'));
            expect_same($afterA, $committed);
            return;
        }
        throw new RuntimeException('Batch accepted: ' . json_encode(array_column($committed['markers'], 'client_uid')));
    },
    'first snapshot ignores a tombstoned layer and its geometry on save and retry' => function () use ($baseLayer, $remoteLayer, $x, $y): void {
        $input = [
            'layers' => [$baseLayer, $remoteLayer],
            'markers' => [array_replace($x, ['layer_client_uid' => 'remote']), $y],
            'dirty_object_ids' => ['Y'],
            'deleted_layer_ids' => ['remote'],
            'dirty_layer_ids' => ['base'],
        ];
        $saved = save_mutations([], $input);
        $retried = save_mutations($saved, $input);
        foreach ([$saved, $retried] as $snapshot) {
            expect_same(['base'], array_column($snapshot['layers'], 'client_uid'));
            expect_same(['Y'], array_column($snapshot['markers'], 'client_uid'));
        }
    },
    'editing an object with a stale version conflicts' => function () use ($beforeA, $baseLayer, $x): void {
        try {
            save_mutations($beforeA, ['layers' => [$baseLayer], 'markers' => [array_replace($x, ['x' => 30, 'updated_at' => 'v3'])],
                'dirty_object_ids' => ['X'], 'object_base_versions' => ['X' => 'older']]);
        } catch (TakeoffObjectConflict $conflict) {
            expect_same(['X'], array_column($conflict->conflicts, 'id'));
            return;
        }
        throw new RuntimeException('Editing X succeeded with a stale object version');
    },
];

$failed = 0;
foreach ($cases as $name => $case) {
    try {
        $case();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        $failed++;
        echo "FAIL $name: {$error->getMessage()}\n";
    }
}
exit($failed === 0 ? 0 : 1);
