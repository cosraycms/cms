<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Celema\Console\Buffer;
use Celema\Console\Io;
use Celema\Core\Request;
use Celema\Quma\Database;
use Celema\Router\Router;
use Cosray\App;
use Cosray\Block\Heading;
use Cosray\Block\RichText as RichTextBlock;
use Cosray\Column;
use Cosray\Console\Commands;
use Cosray\Console\Runtime;
use Cosray\Contract\Columns as ListsColumns;
use Cosray\Contract\Init;
use Cosray\Contract\Title;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Blocks;
use Cosray\Field\Entries;
use Cosray\Field\Option;
use Cosray\Field\Text;
use Cosray\Locales;
use Cosray\Schema\Allows;
use Cosray\Schema\Columns;
use Cosray\Schema\Common;
use Cosray\Schema\Translate;
use Cosray\Schema\Types;
use Cosray\SchemaCheck;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;
use Cosray\Tests\Fixtures\Node\PlainPageWithInit;
use Cosray\Tests\Fixtures\Node\TestArticle;
use Cosray\Tests\Fixtures\Node\TestConditionalEmbeddedDocument;
use Cosray\Tests\Fixtures\Node\TestEmbeddedDocument;
use Cosray\Tests\Fixtures\Node\TestMediaDocument;
use Cosray\Tests\Fixtures\Node\TestNodeWithBlocks;
use Cosray\Tests\Fixtures\Node\TestNodeWithEntries;
use Cosray\Tests\Fixtures\Node\TestSplitFieldsetDocument;
use Cosray\Tests\Fixtures\User\Teacher;
use Cosray\Tests\TestCase;
use Cosray\User;
use Cosray\Users;
use Override;

/** @phpstan-import-type Report from SchemaCheck */
final class SchemaCheckTest extends TestCase
{
	public function testSoundTypesPassWithoutADatabase(): void
	{
		$app = $this->app(
			[
				PlainPageWithInit::class,
				TestArticle::class,
				TestConditionalEmbeddedDocument::class,
				TestEmbeddedDocument::class,
				TestMediaDocument::class,
				TestNodeWithBlocks::class,
				TestNodeWithEntries::class,
			],
			[TestArticlesCollection::class],
			[Teacher::class],
		);
		$report = $this->report($app);

		$this->assertSame([], $report['findings']);
		$this->assertSame('ok', $report['status']);
		$this->assertSame(7, $report['nodes']);
		$this->assertSame(2, $report['users']);
		$this->assertFalse($app->container()->get(Database::class)->connected());
	}

	public function testEveryMistakeOfATypeIsNamedWithItsField(): void
	{
		$report = $this->report($this->app([ManyMistakes::class]));

		$this->assertSame('fail', $report['status']);
		$this->assertSame(
			[
				[ManyMistakes::class, 'title', 'fail'],
				[ManyMistakes::class, 'wide', 'fail'],
				[ManyMistakes::class, 'short', 'fail'],
			],
			self::places($report),
		);
		$this->assertStringContainsString('must be >= 1 and <= 25', $report['findings'][1]['message']);
		$this->assertStringContainsString('is not allowed', $report['findings'][2]['message']);
	}

	public function testAMistakeInARowTypeIsReportedOnceUnderItsClass(): void
	{
		$report = $this->report($this->app([FirstWithRows::class, SecondWithRows::class]));

		$this->assertSame(
			[[BrokenRow::class, 'first', 'fail'], [BrokenRow::class, 'second', 'fail']],
			self::places($report),
		);
	}

	public function testAFieldTheDatabaseFeedsIsSkippedAndHidesNoMistake(): void
	{
		$skipped = $this->report($this->app([ChoosesUser::class]));

		$this->assertSame([[ChoosesUser::class, 'author', 'skip']], self::places($skipped));
		$this->assertSame('ok', $skipped['status']);

		$failed = $this->report($this->app([ChoosesUserWithMistake::class]));

		$this->assertSame(
			[[ChoosesUserWithMistake::class, 'author', 'skip'], [ChoosesUserWithMistake::class, 'short', 'fail']],
			self::places($failed),
		);
		$this->assertSame('fail', $failed['status']);
	}

	public function testATypeThatReadsTheRequestWhenBuiltIsSkipped(): void
	{
		$report = $this->report($this->app([ReadsRequest::class]));

		$this->assertSame([[ReadsRequest::class, null, 'skip']], self::places($report));
		$this->assertSame('ok', $report['status']);
	}

	/** The init() of a type with a broken field never runs, which is no mistake of the other fields. */
	public function testAFieldItsTypeFinishesIsNotBlamedForAnother(): void
	{
		$this->assertSame([], $this->report($this->app([FinishesField::class]))['findings']);
		$this->assertSame(
			[[FinishesFieldWithMistake::class, 'title', 'fail']],
			self::places($this->report($this->app([FinishesFieldWithMistake::class]))),
		);
	}

	public function testMistakesOfNoSingleFieldAreReportedForTheClass(): void
	{
		$report = $this->report($this->app(
			[TestSplitFieldsetDocument::class],
			[RepeatsSort::class],
			[TranslatesField::class],
		));

		$this->assertSame(
			[
				[TestSplitFieldsetDocument::class, null, 'fail'],
				[TranslatesField::class, null, 'fail'],
				[RepeatsSort::class, null, 'fail'],
			],
			self::places($report),
		);
		$this->assertStringContainsString("splits fieldset 'baseFields'", $report['findings'][0]['message']);
	}

	public function testTheCommandListsTheFindingsAndFailsOnAMistake(): void
	{
		[$exit, $output] = $this->schemaCheck($this->app([ChoosesUserWithMistake::class, TestArticle::class]));

		$this->assertSame(1, $exit);
		$this->assertStringContainsString(
			ChoosesUserWithMistake::class . '::$author: Needs the database, which is not reachable.',
			$output,
		);
		$this->assertMatchesRegularExpression('/^problem .*ChoosesUserWithMistake::\$short: /m', $output);
		$this->assertStringContainsString('1 problem, 1 not checked.', $output);
	}

	public function testTheCommandPassesOnWhatItCouldNotCheck(): void
	{
		[$exit, $output] = $this->schemaCheck($this->app([ChoosesUser::class]));

		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString('Checked 1 node type, ', $output);
		$this->assertStringContainsString('0 problems, 1 not checked.', $output);
	}

	/**
	 * An app whose database no one answers for.
	 *
	 * @param list<class-string> $nodes
	 * @param list<class-string> $collections
	 * @param list<class-string<User>> $users
	 */
	private function app(array $nodes, array $collections = [], array $users = []): App
	{
		$config = $this->config([
			'db.dsn' => 'pgsql:host=127.0.0.1;port=1;dbname=missing',
			'error.enabled' => false,
		]);
		$app = new App($config, $this->factory(), new Router(), $this->container());
		$locales = new Locales();
		$locales->add('en', title: 'English');
		$app->load($locales);
		array_map($app->node(...), $nodes);
		array_map($app->user(...), $users);
		$section = $app->section('Content');
		array_map($section->collection(...), $collections);

		return $app->boot();
	}

	/** @return Report */
	private function report(App $app): array
	{
		$runtime = new Runtime($app->container());
		$check = $runtime->get(SchemaCheck::class);
		$this->assertInstanceOf(SchemaCheck::class, $check);

		return $runtime->run($check->report(...));
	}

	/** @return array{int|string, string} */
	private function schemaCheck(App $app): array
	{
		$buffer = new Buffer();
		$exit = new Commands($app, new Io($buffer))->runner()->run(['run', 'schema:check']);

		return [$exit, $buffer->output() . $buffer->errorOutput()];
	}

	/**
	 * @param Report $report
	 * @return list<array{string, ?string, string}>
	 */
	private static function places(array $report): array
	{
		return array_map(
			static fn(array $finding): array => [$finding['class'], $finding['field'], $finding['status']],
			$report['findings'],
		);
	}
}

final class ManyMistakes
{
	#[Common(Heading::class)]
	private Text $title;

	#[Columns(99)]
	private Blocks $wide;

	private Text $sound;

	#[Allows(RichTextBlock::class), Common(Heading::class)]
	private Blocks $short;
}

final class BrokenRow
{
	#[Common(Heading::class)]
	private Text $first;

	#[Common(Heading::class)]
	private Text $second;
}

final class FirstWithRows
{
	#[Allows(BrokenRow::class)]
	private Entries $rows;
}

final class SecondWithRows
{
	#[Allows(BrokenRow::class)]
	private Entries $rows;
}

final class UserOption extends Option
{
	#[Override]
	public function properties(): array
	{
		$this->options(array_column($this->owner->create(Users::class)->list(null, '', 10, 0), 'username', 'uid'));

		return parent::properties();
	}
}

final class ChoosesUser
{
	private UserOption $author;
}

final class ChoosesUserWithMistake
{
	private UserOption $author;

	#[Allows(RichTextBlock::class), Common(Heading::class)]
	private Blocks $short;
}

final class ReadsRequest implements Init, Title
{
	private Text $title;

	private string $method = '';

	public function __construct(
		private readonly Request $request,
	) {}

	#[Override]
	public function init(): void
	{
		$this->method = $this->request->method();
	}

	#[Override]
	public function title(): string
	{
		return $this->method;
	}
}

/** Throws in the editor until its node named what it is about. */
final class TopicText extends Text
{
	private string $topic = '';

	public function about(string $topic): void
	{
		$this->topic = $topic;
	}

	#[Override]
	public function properties(): array
	{
		if ($this->topic === '') {
			throw new RuntimeException('A topic field needs a topic');
		}

		return parent::properties();
	}
}

final class FinishesField implements Init
{
	private TopicText $topic;

	#[Override]
	public function init(): void
	{
		$this->topic->about('schemas');
	}
}

final class FinishesFieldWithMistake implements Init
{
	private TopicText $topic;

	#[Common(Heading::class)]
	private Text $title;

	#[Override]
	public function init(): void
	{
		$this->topic->about('schemas');
	}
}

#[Types(TestArticle::class)]
final class RepeatsSort implements ListsColumns
{
	#[Override]
	public function columns(): array
	{
		return [Column::text('Title', 'title')->sort('title'), Column::text('Again', 'title')->sort('title')];
	}
}

final class TranslatesField extends User
{
	#[Translate]
	protected Text $motto;
}
