<?php

declare(strict_types=1);

use DramaLlama\MindPoisoning4\Policy;

require_once dirname(__DIR__) . '/CHIM/Plugins/mind-poisoning/src/Policy.php';

$failures = [];
$expectTargets = static function (
    string $label,
    string $text,
    array $catalog,
    array $playerNames,
    array $expected,
) use (&$failures): void {
    $actual = array_map(
        static fn (array $target): string => $target['targetKind'] . ':'
            . ($target['targetCharacterId'] ?? '-') . ':' . $target['name'],
        Policy::subjectTargets($text, $catalog, [], $playerNames),
    );
    if ($actual === $expected) {
        echo "PASS $label\n";
        return;
    }

    $failures[] = $label;
    fwrite(STDERR, "FAIL $label\nExpected: " . var_export($expected, true)
        . "\nActual:   " . var_export($actual, true) . "\n");
};

$manCalled = [['characterId' => 10, 'name' => "Man Called 'L'"]];
foreach ([
    'a man',
    'the man',
    'busy man',
    'called',
] as $generic) {
    $expectTargets("generic phrase does not resolve Man Called L: $generic", $generic, $manCalled, [], []);
}
$expectTargets('explicit Man Called L resolves', "Man Called 'L'", $manCalled, [], ["npc:10:Man Called 'L'"]);

$namedActors = [
    ['characterId' => 11, 'name' => 'The Old Man'],
    ['characterId' => 12, 'name' => 'Letter Carrier'],
    ['characterId' => 13, 'name' => 'Jarl Balgruuf'],
];
$expectTargets(
    'full names match with articles and title capitalization',
    'The Old Man met the Letter Carrier before jarl Balgruuf.',
    $namedActors,
    [],
    ['npc:11:The Old Man', 'npc:12:Letter Carrier', 'npc:13:Jarl Balgruuf'],
);
$expectTargets('ordinary words do not resolve Old Man or Letter Carrier aliases', 'an old road and my letter', $namedActors, [], []);
$expectTargets('bare Jarl title is not an actor name', 'The jarl is here.', $namedActors, [], []);

$expectTargets(
    'lowercase possessive Bruce resolves a unique alias',
    "bruce's warning",
    [['characterId' => 20, 'name' => 'Bruce Banner']],
    [],
    ['npc:20:Bruce Banner'],
);
$sharedBruce = [
    ['characterId' => 21, 'name' => 'Bruce Banner'],
    ['characterId' => 22, 'name' => 'Bruce Wayne'],
];
$expectTargets('ambiguous Bruce alias is refused', "Bruce's warning", $sharedBruce, [], []);
$expectTargets('explicit full name survives shared Bruce alias', 'Bruce Banner spoke.', $sharedBruce, [], ['npc:21:Bruce Banner']);

$titled = [
    ['characterId' => 31, 'name' => 'Sister Charlotta'],
    ['characterId' => 32, 'name' => 'Aunt Cass'],
    ['characterId' => 33, 'name' => 'Elder Othreloth'],
    ['characterId' => 34, 'name' => 'Elsa Bloodstone'],
    ['characterId' => 35, 'name' => 'Arch-Mage Savos'],
    ['characterId' => 36, 'name' => 'Legate Rikke'],
];
$expectTargets('kinship alone identifies nobody', 'My sister saw your aunt and the elder.', $titled, [], []);
$expectTargets('kinship leaves the named subject intact', 'Your sister Elsa spoke.', $titled, [], ['npc:34:Elsa Bloodstone']);
$expectTargets(
    'unique names resolve without titles',
    'Charlotta and Cass spoke to Othreloth.',
    $titled,
    [],
    ['npc:31:Sister Charlotta', 'npc:32:Aunt Cass', 'npc:33:Elder Othreloth'],
);
$expectTargets('ranks alone identify nobody', 'The arch-mage met the legate.', $titled, [], []);
$expectTargets('names resolve without ranks', 'Savos met Rikke.', $titled, [], ['npc:35:Arch-Mage Savos', 'npc:36:Legate Rikke']);
$titled[] = ['characterId' => 37, 'name' => 'Lady Charlotta'];
$expectTargets('shared name after titles is ambiguous', 'Charlotta spoke.', $titled, [], []);
$expectTargets('full title disambiguates', 'Sister Charlotta spoke.', $titled, [], ['npc:31:Sister Charlotta']);

$orphanHawke = [['characterId' => 41, 'name' => 'Hawke', 'hasActor' => false]];
$expectTargets('same-name orphan does not block Player Hawke', 'Hawke is a good man.', $orphanHawke, ['Hawke'], ['player:-:Hawke']);
$expectTargets(
    'same-name active actor blocks Player Hawke',
    'Hawke is a good man.',
    [['characterId' => 42, 'name' => 'Hawke', 'hasActor' => true]],
    ['Hawke'],
    [],
);
$expectTargets(
    'same-name row without actor metadata remains conservatively ambiguous',
    'Hawke is a good man.',
    [['characterId' => 43, 'name' => 'Hawke']],
    ['Hawke'],
    [],
);
$expectTargets(
    'mixed active and orphan same-name rows block Player Hawke',
    'Hawke is a good man.',
    [
        ['characterId' => 44, 'name' => 'Hawke', 'hasActor' => false],
        ['characterId' => 45, 'name' => 'Hawke', 'hasActor' => true],
    ],
    ['Hawke'],
    [],
);

$expectTargets('unrelated actorless subject remains targetable', 'Runa spoke.', [['characterId' => 56, 'name' => 'Runa', 'hasActor' => false]], [], ['npc:56:Runa']);

$orphanLongerHawke = [['characterId' => 51, 'name' => 'Hawke Smith', 'hasActor' => false]];
$expectTargets('orphan longer name does not steal bare Hawke', 'Hawke was told.', $orphanLongerHawke, ['Hawke'], ['player:-:Hawke']);
$expectTargets('longer orphan name is not misreported as Player Hawke', 'Hawke Smith was told.', $orphanLongerHawke, ['Hawke'], []);
$expectTargets(
    'orphan name does not suppress unrelated active actor or Player',
    'Hawke spoke with Jarl Balgruuf.',
    [
        ['characterId' => 52, 'name' => 'Hawke Smith', 'hasActor' => false],
        ['characterId' => 53, 'name' => 'Jarl Balgruuf'],
    ],
    ['Hawke'],
    ['player:-:Hawke', 'npc:53:Jarl Balgruuf'],
);

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " identity regression(s) failed.\n");
    exit(1);
}
echo "All identity regressions passed.\n";