<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZonePilot\SecondaryFeed;

final class SecondaryFeedTest extends TestCase
{
    private static function snapshot(array $zones = [], array $override = []): string
    {
        return json_encode(array_replace(['version'=>1,'complete'=>true,'node'=>'ns2','zones'=>$zones],$override),JSON_THROW_ON_ERROR);
    }

    public function testValidSnapshotIncludingReverseZone(): void
    {
        self::assertSame(
            ['example.net.' => true, '10.in-addr.arpa.' => true],
            SecondaryFeed::parse(self::snapshot(['example.net.', '10.in-addr.arpa.']), 'ns2')
        );
    }

    public function testEmptySnapshotAccepted(): void
    {
        self::assertSame([], SecondaryFeed::parse(self::snapshot(), 'ns2'));
    }

    public static function invalidSnapshots(): iterable
    {
        foreach ([
            'wrong version'=>self::snapshot([],['version'=>2]),
            'incomplete'=>self::snapshot([],['complete'=>false]),
            'wrong node'=>self::snapshot([],['node'=>'ns3']),
            'not a list'=>self::snapshot([],['zones'=>['bad'=>'example.net.']]),
            'duplicate'=>self::snapshot(['example.net.','example.net.']),
            'non-canonical'=>self::snapshot(['EXAMPLE.NET.']),
            'missing dot'=>self::snapshot(['example.net']),
            'invalid name'=>self::snapshot(['a..net.']),
            'invalid type'=>self::snapshot([42]),
            'non-object'=>'null',
        ] as $label => $body) {
            yield $label => [$body];
        }
    }

    #[DataProvider('invalidSnapshots')]
    public function testRejectInvalidSnapshot(string $body): void
    {
        $this->expectException(RuntimeException::class);
        SecondaryFeed::parse($body, 'ns2');
    }

    public function testRejectBrokenJson(): void
    {
        $this->expectException(JsonException::class);
        SecondaryFeed::parse('{', 'ns2');
    }
}
