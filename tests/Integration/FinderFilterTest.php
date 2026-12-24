<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Cosray\Exception\ParserException;
use Cosray\Field\Text;
use Cosray\Tests\IntegrationTestCase;

final class FinderFilterTest extends IntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$this->loadFixtures('basic-types');
		$type = (int) $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-widget'")->one()['type'];

		foreach ([['filter-a', 'Apple', 3], ['filter-b', 'banana', 7], ['filter-c', 'Cherry', null]] as [
			$uid,
			$title,
			$rank,
		]) {
			$content = ['title' => ['type' => Text::class, 'value' => ['zxx' => $title]]];

			if ($rank !== null) {
				$content['rank'] = ['type' => Text::class, 'value' => ['zxx' => $rank]];
			}

			$this->createTestNode(['uid' => $uid, 'type' => $type, 'content' => $content]);
		}
	}

	public function testOperatorsCompareContentFieldsAndBuiltins(): void
	{
		$this->assertMatches(['filter-a'], ['title' => 'Apple']);
		$this->assertMatches(['filter-b', 'filter-c'], ['title' => ['ne' => 'Apple']]);
		$this->assertMatches(['filter-b'], ['rank' => ['gt' => 5]]);
		$this->assertMatches(['filter-a'], ['rank' => ['gte' => 3, 'lt' => 7]]);
		$this->assertMatches(['filter-a', 'filter-c'], ['title' => ['in' => ['Apple', 'Cherry']]]);
		$this->assertMatches(['filter-b'], ['title' => ['nin' => ['Apple', 'Cherry']]]);
		$this->assertMatches(['filter-b'], ['title' => ['like' => 'ban%']]);
		$this->assertMatches(['filter-a', 'filter-b'], ['title' => ['ilike' => '%A%']]);
		$this->assertMatches(['filter-c'], ['rank' => ['exists' => false]]);
		$this->assertMatches(['filter-a', 'filter-b'], ['rank' => ['exists' => true]]);
		$this->assertMatches(['filter-a', 'filter-b', 'filter-c'], ['parent' => ['null' => true]]);
		$this->assertMatches(['filter-c'], ['uid' => 'filter-c']);
	}

	public function testFiltersCombineWithAndOrAndNot(): void
	{
		$this->assertMatches(['filter-a', 'filter-c'], ['or' => [['title' => 'Apple'], ['uid' => 'filter-c']]]);
		$this->assertMatches(['filter-b'], [
			'and' => [['rank' => ['exists' => true]], ['not' => ['title' => 'Apple']]],
		]);
		$this->assertMatches(['filter-a'], ['title' => ['ilike' => 'a%'], 'rank' => 3]);
	}

	public function testValuesNeedNoQuoting(): void
	{
		$this->assertMatches([], ['title' => "Apple' OR '1'='1"]);
		$this->assertMatches([], ['title' => ['in' => ["x'); DROP TABLE cms.nodes; --"]]]);
	}

	public function testStringsMatchExactlyWhatTheySay(): void
	{
		$type = (int) $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-widget'")->one()['type'];
		$values = [
			"it's",
			"dogs'",
			"'quoted'",
			'say "hi"',
			'C:\\temp',
			'ends with \\',
			'\\"',
			'\\\\"',
			"line\nbreak",
			'what ? is :this',
			// Quma's static placeholders: a known one, an unknown one, and a broken one.
			'/*:cms.prefix:*/nodes',
			'a /*:nope:*/ b',
			'/*: open',
			'Ü 日本 😀',
		];

		foreach ($values as $i => $value) {
			$this->createTestNode([
				'uid' => "filter-exact-{$i}",
				'type' => $type,
				'content' => ['title' => ['type' => Text::class, 'value' => ['zxx' => $value]]],
			]);
		}

		foreach ($values as $i => $value) {
			$this->assertMatches(["filter-exact-{$i}"], ['title' => $value]);
		}
	}

	public function testNoValueIsTakenForAPlaceholder(): void
	{
		$value = "/*:nope:*/ and '/*:cms.prefix:*/'";

		foreach (['title', 'uid', 'path', 'path.en', 'references', 'references.related'] as $field) {
			$this->assertMatches([], [$field => $value]);
			$this->assertMatches([], [$field => ['in' => [$value, '/*:']]]);
		}

		$this->assertMatches([], ['title' => ['like' => "%{$value}"]]);
		$this->assertMatches([], ['path' => ['ilike' => "%{$value}"]]);

		$nodes = $this->createCms()->nodes()->types('test-widget');
		$this->assertSame(0, $nodes->match(['uid' => $value])->count());
	}

	public function testExistsReadsALocaleWithADash(): void
	{
		$type = (int) $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-widget'")->one()['type'];
		$this->createTestNode([
			'uid' => 'filter-dash',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['fr-CA' => 'Bleuet']]],
		]);

		$this->assertMatches(['filter-dash'], ['title.fr-CA' => ['exists' => true]]);
		$this->assertMatches(['filter-a', 'filter-b', 'filter-c'], ['title.fr-CA' => ['exists' => false]]);
		$this->assertMatches([], ['title.fr' => ['exists' => true]]);
	}

	public function testAStringDoesNotMatchAnotherOneThatOnlyLooksLikeIt(): void
	{
		foreach (["Apple'", "'Apple", '\\Apple', '\\x41pple', '\\u0041pple', 'Apple\\', 'x\\\\" || 1 == 1'] as $value) {
			$this->assertMatches([], ['title' => $value]);
		}
	}

	public function testInvalidFiltersAreRejected(): void
	{
		$invalid = [
			[],
			[['title' => 'Apple']],
			['title' => ['regex' => 'x']],
			['title' => ['lt' => null]],
			['title' => ['in' => []]],
			['title' => ['in' => [['nested']]]],
			['title' => ['exists' => 'yes']],
			['title' => ['null' => 1]],
			["title') OR 1=1 --" => 'x'],
			['or' => ['title' => 'x']],
			['not' => 'x'],
			['uid' => ['exists' => true]],
			['creator' => 'someone'],
			['title' => ['eq' => ['a' => 1]]],
			// PostgreSQL would only see what comes before the null byte.
			['title' => "Apple\0"],
			['uid' => "filter-a\0"],
			['uid' => ['in' => ["filter-a\0"]]],
			$this->nested(9),
		];

		foreach ($invalid as $filter) {
			try {
				iterator_to_array($this->createCms()->nodes()->types('test-widget')->match($filter, ['uid', 'parent']));
				$this->fail('Accepted ' . json_encode($filter));
			} catch (ParserException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	/** @param array<array-key, mixed> $filter */
	private function assertMatches(array $uids, array $filter): void
	{
		$nodes = $this->createCms()->nodes()->types('test-widget')->match($filter)->order('uid');
		$found = array_map(static fn(object $node): string => $node->meta->uid, iterator_to_array($nodes));

		$this->assertSame($uids, $found, json_encode($filter));
	}

	/** @return array<string, mixed> */
	private function nested(int $depth): array
	{
		$filter = ['title' => 'x'];

		for ($i = 0; $i < $depth; $i++) {
			$filter = ['not' => $filter];
		}

		return $filter;
	}
}
