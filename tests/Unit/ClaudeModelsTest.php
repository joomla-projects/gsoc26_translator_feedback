<?php

/**
 * @package     Joomla.Tests
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Joomla\Component\Translations\Tests\Unit;

use Joomla\Component\Translations\Administrator\Claude\ClaudeModel;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelCatalogue;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelList;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelSource;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Which Claude model a setting stands for, and what happens when Anthropic cannot be asked.
 *
 * A site that follows "the latest Sonnet" changes model without anyone touching it, so what
 * counts as the latest, and what is used when the list cannot be fetched, has to be certain.
 *
 * @since  4.1.0
 */
final class ClaudeModelsTest extends TestCase
{
    /**
     * The latest model of a line is the last one released, whatever order the reply has.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testTheLatestOfALineIsTheLastOneReleased(): void
    {
        $list = ClaudeModelList::fromApi(
            self::reply(
                self::entry('claude-sonnet-5', 'sonnet', '2026-06-30'),
                self::entry('claude-opus-9', 'opus', '2027-05-01'),
                self::entry('claude-sonnet-6', 'sonnet', '2027-03-01'),
                self::entry('claude-sonnet-5-6', 'sonnet', '2026-12-21')
            )
        );

        $this->assertSame('claude-sonnet-6', $list->latest('sonnet')->id);
        $this->assertSame('claude-opus-9', $list->all()[0]->id);
        $this->assertNull($list->latest('haiku'));
    }

    /**
     * A deprecated model is only the latest when its line has nothing else.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testADeprecatedModelIsPassedOver(): void
    {
        $old = self::entry('old', 'opus', '2026-01-01');
        $new = self::entry('new', 'opus', '2026-02-01', ['lifecycle' => 'deprecated', 'retires_at' => '2027-01-22T00:00:00Z']);

        $this->assertSame('old', ClaudeModelList::fromApi(self::reply($new, $old))->latest('opus')->id);

        $latest = ClaudeModelList::fromApi(self::reply($new))->latest('opus');

        $this->assertSame('new', $latest->id);
        $this->assertTrue($latest->deprecated);
        $this->assertSame('2027-01-22T00:00:00Z', $latest->retiresAt);
    }

    /**
     * Models the plugins cannot use are not offered: retired ones, and ones without structured outputs.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testModelsThePluginsCannotUseAreLeftOut(): void
    {
        $list = ClaudeModelList::fromApi(
            self::reply(
                self::entry('retired', 'sonnet', '2027-01-03', ['lifecycle' => 'retired']),
                self::entry('no-schema', 'sonnet', '2027-01-02', ['capabilities' => ['structured_outputs' => ['supported' => false]]]),
                self::entry('unknown', 'sonnet', '2027-01-02', ['capabilities' => null]),
                self::entry('usable', 'sonnet', '2027-01-01')
            )
        );

        $this->assertSame(['usable'], array_map(static fn(ClaudeModel $model): string => $model->id, $list->all()));
    }

    /**
     * The effort levels are the ones the API says the model takes.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testTheEffortLevelsComeFromTheApi(): void
    {
        $none = ['capabilities' => ['structured_outputs' => ['supported' => true], 'effort' => ['supported' => false, 'low' => ['supported' => false]]]];
        $list = ClaudeModelList::fromApi(self::reply(self::entry('a', 'haiku', '2026-10-07'), self::entry('b', 'haiku', '2025-10-15', $none)));

        $this->assertTrue($list->find('a')->takesEffort('low'));
        $this->assertFalse($list->find('b')->takesEffort('low'));
    }

    /**
     * A model stored under its id without a date is found in a list that has the date.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testAModelIsFoundUnderItsIdWithoutADate(): void
    {
        $list = ClaudeModelList::fromApi(self::reply(self::entry('claude-haiku-4-5-20251001', 'haiku', '2025-10-15')));

        $this->assertSame('claude-haiku-4-5-20251001', $list->find('claude-haiku-4-5')->id);
        $this->assertNull($list->find('claude-haiku-4'));
    }

    /**
     * Lines are listed from light to capable, and one that did not exist yet is offered too.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testANewLineIsOfferedAfterTheKnownOnes(): void
    {
        $list = ClaudeModelList::fromApi(
            self::reply(
                self::entry('n', 'novel', '2027-02-01'),
                self::entry('o', 'opus', '2027-01-01'),
                self::entry('x', null, '2027-01-01'),
                self::entry('h', 'haiku', '2026-01-01')
            )
        );

        $this->assertSame(['haiku', 'opus', 'novel'], $list->lines());
    }

    /**
     * The shipped list can answer every setting an earlier version of the plugins could store.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testTheShippedListKnowsTheEarlierChoices(): void
    {
        foreach (['claude-opus-4-8', 'claude-sonnet-5', 'claude-haiku-4-5'] as $id) {
            $this->assertNotNull(ClaudeModelList::shipped()->find($id), $id);
        }

        $this->assertFalse(ClaudeModelList::shipped()->find('claude-haiku-4-5')->takesEffort('low'));
        $this->assertNotNull(ClaudeModelList::shipped()->latest('sonnet'));
    }

    /**
     * The list is fetched once a day, and a new model is then followed by itself.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testANewModelIsFollowedOnceTheListIsADayOld(): void
    {
        $source = self::source(
            self::reply(self::entry('sonnet-a', 'sonnet', '2026-12-21')),
            self::reply(self::entry('sonnet-a', 'sonnet', '2026-12-21'), self::entry('sonnet-b', 'sonnet', '2027-03-01'))
        );
        $store  = self::store();

        $ask = static fn(string $setting, int $now): string => (new ClaudeModelCatalogue($source, $store))->modelFor($setting, 'key', $now)->id;

        $this->assertSame('sonnet-a', $ask('latest:sonnet', 1000));
        $this->assertSame('sonnet-a', $ask('latest:sonnet', 1000 + 86399));
        $this->assertSame(1, $source->asked);
        $this->assertSame('sonnet-b', $ask('latest:sonnet', 1000 + 86400));
        $this->assertSame('sonnet-a', $ask('sonnet-a', 1000 + 86400), 'A fixed version stays what it is');
        $this->assertSame(2, $source->asked);
    }

    /**
     * While Anthropic cannot be reached the last list is used, and it is not asked at every request.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testAFailureKeepsTheLastListAndWaitsBeforeTryingAgain(): void
    {
        $source    = self::source(self::reply(self::entry('sonnet-z', 'sonnet', '2030-01-01')), null, 'not a list');
        $catalogue = new ClaudeModelCatalogue($source, self::store());

        $catalogue->models('key', 0);
        $this->assertFalse($catalogue->failed());

        $this->assertSame('sonnet-z', $catalogue->modelFor('latest:sonnet', 'key', 90000)->id);
        $this->assertTrue($catalogue->failed());

        $catalogue->models('key', 90599);
        $this->assertSame(2, $source->asked);

        $this->assertSame('sonnet-z', $catalogue->modelFor('latest:sonnet', 'key', 90600)->id, 'An unreadable reply replaces nothing');
        $this->assertSame(3, $source->asked);
    }

    /**
     * A first fetch that fails falls back on the shipped list, also when nothing can be stored.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testWithoutAnyListTheShippedOneIsUsed(): void
    {
        $source    = self::source(null, null);
        $catalogue = new ClaudeModelCatalogue($source, self::store(false));
        $expected  = ClaudeModelList::shipped()->latest('sonnet')->id;

        $this->assertSame($expected, $catalogue->modelFor('latest:sonnet', 'key', 0)->id);
        $this->assertSame($expected, $catalogue->modelFor('latest:sonnet', 'key', 1)->id);
        $this->assertSame(1, $source->asked);
    }

    /**
     * Without an API key nothing is asked.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testWithoutAKeyNothingIsAsked(): void
    {
        $source = self::source();

        $this->assertNotSame([], (new ClaudeModelCatalogue($source, self::store()))->models('')->all());
        $this->assertSame(0, $source->asked);
    }

    /**
     * A model that is not in the list is asked for as it was set; a line that is not there is an error.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function testAnUnlistedModelIsStillAskedFor(): void
    {
        $catalogue = new ClaudeModelCatalogue(self::source(self::reply(self::entry('a', 'opus', '2027-01-01'))), self::store());

        $this->assertSame('claude-gone', $catalogue->modelFor('claude-gone', 'key', 0)->id);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"sonnet"');

        $catalogue->modelFor('latest:sonnet', 'key', 0);
    }

    /**
     * One model as the Models API describes it.
     *
     * @param   string       $id       The model id.
     * @param   string|null  $line     The line.
     * @param   string       $created  The release date.
     * @param   array        $extra    What is different about it.
     *
     * @return  array
     *
     * @since   4.1.0
     */
    private static function entry(string $id, ?string $line, string $created, array $extra = []): array
    {
        $yes = ['supported' => true];

        return $extra + [
            'type'         => 'model',
            'id'           => $id,
            'display_name' => strtoupper($id),
            'line'         => $line,
            'created_at'   => $created . 'T00:00:00Z',
            'lifecycle'    => 'active',
            'retires_at'   => null,
            'capabilities' => [
                'structured_outputs' => $yes,
                'effort'             => ['supported' => true, 'low' => $yes, 'medium' => $yes, 'high' => $yes],
            ],
        ];
    }

    /**
     * A reply of the Models API.
     *
     * @param   array  ...$entries  The models in it.
     *
     * @return  string
     *
     * @since   4.1.0
     */
    private static function reply(array ...$entries): string
    {
        return json_encode(['data' => $entries, 'has_more' => false]);
    }

    /**
     * A source that gives these replies one after the other; null is a failure.
     *
     * @param   string|null  ...$replies  The replies.
     *
     * @return  ClaudeModelSource
     *
     * @since   4.1.0
     */
    private static function source(?string ...$replies): ClaudeModelSource
    {
        return new class ($replies) implements ClaudeModelSource {
            public int $asked = 0;

            public function __construct(private array $replies)
            {
            }

            public function fetch(string $apiKey): string
            {
                return $this->replies[$this->asked++] ?? throw new RuntimeException('No connection');
            }
        };
    }

    /**
     * A store in memory.
     *
     * @param   boolean  $works  Whether it keeps anything.
     *
     * @return  ClaudeModelStore
     *
     * @since   4.1.0
     */
    private static function store(bool $works = true): ClaudeModelStore
    {
        return new class ($works) implements ClaudeModelStore {
            private array $data = [];

            public function __construct(private bool $works)
            {
            }

            public function read(string $id): ?array
            {
                return $this->data[$id] ?? null;
            }

            public function write(string $id, array $data): void
            {
                if ($this->works) {
                    $this->data[$id] = $data;
                }
            }
        };
    }
}
