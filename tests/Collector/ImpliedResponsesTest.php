<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Collector;

use PHPUnit\Framework\TestCase;
use PTGS\TypeBridge\Collector\EndpointContractCollector;
use PTGS\TypeBridge\Collector\PhpDocTypeCollector;
use PTGS\TypeBridge\Collector\ResponseClassCollector;
use PTGS\TypeBridge\Emitter\TypeScriptEmitter;
use PTGS\TypeBridge\Model\CollectedEndpointContract;
use PTGS\TypeBridge\PHPStan\Support\ApiMethodInspector;
use PTGS\TypeBridge\Resolver\EnumResolver;
use PTGS\TypeBridge\Support\DomainMapper;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Controller\NoteController;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Controller\TeamNoteController;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\NoteResponse;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\RefusedResponse;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\SlowDownResponse;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\TeamRequiredResponse;
use RuntimeException;

/**
 * An attribute that makes the application answer an endpoint (`ImpliesResponses`) puts those
 * responses in the contract of every endpoint carrying it, on its class, the method or a parameter,
 * beside what its #[ApiResponses] lists.
 */
final class ImpliedResponsesTest extends TestCase
{
    private const string SRC = __DIR__ . '/../Fixture/ImpliedResponseFixtures';

    public function test_an_attribute_on_the_class_implies_its_responses_for_each_of_its_endpoints(): void
    {
        self::assertSame(
            [NoteResponse::class, TeamRequiredResponse::class, RefusedResponse::class],
            self::responsesOf('ListTeamNotes'),
        );
    }

    public function test_the_class_the_method_and_each_parameter_imply_theirs_and_a_response_implied_twice_is_there_once(): void
    {
        self::assertSame(
            [NoteResponse::class, TeamRequiredResponse::class, RefusedResponse::class, SlowDownResponse::class],
            self::responsesOf('UpdateTeamNote'),
        );
    }

    public function test_a_response_listed_and_implied_is_there_once_where_it_is_listed(): void
    {
        self::assertSame(
            [NoteResponse::class, RefusedResponse::class, TeamRequiredResponse::class],
            self::responsesOf('DeleteTeamNote'),
        );
    }

    public function test_an_attribute_implying_nothing_adds_nothing(): void
    {
        self::assertSame([NoteResponse::class], self::responsesOf('ListNotes'));
        self::assertSame([NoteResponse::class, RefusedResponse::class], self::responsesOf('ShowNote'));
    }

    public function test_the_response_map_has_each_implied_status(): void
    {
        $responses = new ResponseClassCollector();
        $enums = new EnumResolver();
        $enums->scanDirectory(self::SRC);

        $notes = (new TypeScriptEmitter(enumResolver: $enums, domainMapper: new DomainMapper('/tmp/type-bridge-output')))->emit(
            (new PhpDocTypeCollector())->collect(self::SRC),
            $responses->collect(self::SRC),
            (new EndpointContractCollector())->collect(self::SRC, $responses->collectIndex(self::SRC)),
        )['Notes'];

        self::assertStringContainsString(
            "export type UpdateTeamNoteEndpointMap = {\n  200: NoteResponse;\n  400: TeamRequiredResponse;\n  403: RefusedResponse;\n  409: SlowDownResponse;\n};",
            $notes,
        );
    }

    public function test_the_rules_read_an_implied_response_as_declared(): void
    {
        $inspector = new ApiMethodInspector();

        self::assertSame(
            [NoteResponse::class, TeamRequiredResponse::class, RefusedResponse::class, SlowDownResponse::class],
            $inspector->inspect(TeamNoteController::class, 'updateTeamNoteAction')?->declaredResponses,
        );
        self::assertSame(
            [NoteResponse::class],
            $inspector->inspect(NoteController::class, 'listNotesAction')?->declaredResponses,
        );
    }

    public function test_a_status_listed_with_one_class_and_implied_with_another_fails_naming_both(): void
    {
        $src = __DIR__ . '/../Fixture/ImpliedStatusClashFixtures';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/answers 403 with both ".*NotYoursResponse" \(listed in #\[ApiResponses\]\) and ".*RefusedResponse" \(#\[Owned\] on \$note\)\. .*answer it with the class the attribute implies/');

        (new EndpointContractCollector())->collect($src, (new ResponseClassCollector())->collectIndex($src));
    }

    public function test_an_implied_response_that_is_no_collected_class_fails_naming_the_attribute(): void
    {
        $src = __DIR__ . '/../Fixture/ImpliedUnknownFixtures';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/references unknown response class ".*RefusedResponse", implied by its #\[Owned\] on \$note\./');

        (new EndpointContractCollector())->collect($src, (new ResponseClassCollector())->collectIndex($src));
    }

    /**
     * @return list<string>
     */
    private static function responsesOf(string $endpoint): array
    {
        $contracts = (new EndpointContractCollector())->collect(self::SRC, (new ResponseClassCollector())->collectIndex(self::SRC));
        $byName = array_column($contracts['Notes'], null, 'name');
        $contract = $byName[$endpoint] ?? null;
        self::assertInstanceOf(CollectedEndpointContract::class, $contract, $endpoint . ' is collected');

        return array_map(static fn(object $response): string => $response->className, $contract->responses);
    }
}
