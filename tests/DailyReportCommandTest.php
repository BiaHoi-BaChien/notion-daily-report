<?php

declare(strict_types=1);

namespace Tests;

use App\DailyReportCommand;
use App\DateFilter;
use App\Exception\NotionApiException;
use App\Exception\OpenAIException;
use App\Logger;
use App\NotionClientInterface;
use App\OpenAIClientInterface;
use App\MailNotifierInterface;
use App\PropertyExtractor;
use App\ReportBuilder;
use App\SlackNotifier;
use App\SlackNotifierInterface;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DailyReportCommandTest extends TestCase
{
    public function testDeadlineOverviewDistinguishesEmptyFailedAndPartiallyParsedSources(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $task = $this->projectTaskPage('期限タスク', '2026-09-11', 'Doing', '案件');
        $broken = $task;
        unset($broken['properties']['By when']);
        foreach ([
            [[], null, false],
            [new RuntimeException('Notion unavailable'), '本日期限：取得不可', false],
            [[$task], null, true],
            [[$task, $broken], '本日期限：取得不可', true],
        ] as [$pages, $expected, $hasTasks]) {
            $config = $this->config();
            $config['sources'][] = [
                'name' => '各案件のタスク', 'role' => '期限', 'data_source_id' => 'project-tasks',
                'date_property' => 'By when', 'status_property' => 'Status',
                'lookback_days' => 0, 'lookahead_days' => 5, 'exclude_statuses' => ['Release', 'Archived'],
            ];
            $notion = new StubNotionClient(['source-id' => [$this->page('予定', '2026-09-11', '未着手')], 'project-tasks' => $pages]);
            $slack = new StubSlackNotifier();
            $mail = new StubMailNotifier();
            $command = new DailyReportCommand($config, $notion, new PropertyExtractor($tz), new DateFilter($tz), new ReportBuilder($tz), new Logger(sys_get_temp_dir() . '/brief-deadlines.log', $tz), $tz, false, $slack, null, $mail);
            self::assertSame(0, $command->run(['daily_report.php', '--date=2026-09-11']));
            foreach ([$slack->sentText, $mail->sentBody, $mail->sentPlainBody] as $report) {
                if ($expected === null) {
                    self::assertStringNotContainsString('本日期限：取得不可', $report);
                } else {
                    self::assertStringContainsString($expected, $report);
                }
                self::assertSame($hasTasks, str_contains($report, '期限タスク'));
            }
        }
    }

    public function testRunsCliReportWithStubbedNotionClient(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->config(),
            new StubNotionClient([
                $this->page('Old task', '2026-04-15', '未着手'),
                $this->page('Today task', '2026-04-16', '未着手'),
                $this->page('Upcoming task', '2026-04-18', null),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('今日の予定', $report);
        self::assertStringContainsString('Today task', $report);
        self::assertStringNotContainsString('Old task', $report);
        self::assertStringContainsString('以降の予定', $report);
        self::assertStringContainsString('Upcoming task', $report);
        self::assertFileExists($logPath);
    }

    public function testPreservesUntimedUtf8TitlesThroughSummaryAndDelivery(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        foreach (['テスト', 'あいう', '【進捗確認】', '・テスト'] as $title) {
            foreach ([false, true] as $aiEnabled) {
                $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
                $notion = new StubNotionClient([$this->page($title, '2026-09-21', '未着手')]);
                $slack = new StubSlackNotifier();
                $mail = new StubMailNotifier();
                $openai = new StubOpenAIClient($title);
                $config = $this->config();
                $config['openai'] = ['enabled' => $aiEnabled];
                $config['notion_report'] = ['enabled' => true, 'data_source_id' => 'report-source-id'];
                $command = new DailyReportCommand(
                    $config,
                    $notion,
                    new PropertyExtractor($timezone),
                    new DateFilter($timezone),
                    new ReportBuilder($timezone),
                    new Logger($logPath, $timezone),
                    $timezone,
                    false,
                    $slack,
                    $openai,
                    $mail
                );

                self::assertSame(0, $command->run(['daily_report.php', '--date=2026-09-21']), $title);
                self::assertSame('', $openai->receivedSchedule);
                foreach ([$slack->sentText, $mail->sentBody, $mail->sentPlainBody] as $report) {
                    self::assertNotNull($report);
                    self::assertStringContainsString($title, $report);
                    self::assertStringNotContainsString('今日の要点', $report);
                }
                self::assertCount(1, $notion->createdPages);
                $blocks = $notion->createdPages[0]['children'];
                self::assertSame($title, $blocks[0]['callout']['children'][0]['bulleted_list_item']['rich_text'][0]['text']['content']);
                self::assertIsString(json_encode($blocks, JSON_THROW_ON_ERROR));
            }
        }
    }

    public function testPreservesUtf8BirthdayNamesInNotionBlocks(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $builder = new ReportBuilder($timezone);
        $today = new DateTimeImmutable('2026-09-21', $timezone);
        foreach (['テスト', 'あいう', '・テスト'] as $title) {
            $item = $this->extractedItem($title, '2026-09-21', '誕生日', '誕生日確認', '2026-09-21');
            $item['extra'] = ['birthdate' => '1990-09-21', 'age' => '36'];
            $blocks = $builder->renderNotionBlocks(null, $builder->classifyAndSort([$item], $today), $today);
            $callouts = array_values(array_filter($blocks, static fn (array $block): bool =>
                ($block['callout']['rich_text'][0]['text']['content'] ?? null) === 'その他'
            ));

            self::assertCount(1, $callouts);
            $richText = $callouts[0]['callout']['children'][0]['bulleted_list_item']['rich_text'];
            self::assertSame('誕生日：' . $title . '｜1990年09月21日｜36歳', $richText[0]['text']['content']);
            self::assertIsString(json_encode($blocks, JSON_THROW_ON_ERROR));
        }
    }

    public function testIncludesAnActiveCalendarRangeThatStartedBeforeToday(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();
        $config = $this->config();
        $config['sources'][0] = [
            'enabled' => true,
            'name' => 'カレンダー',
            'role' => '今日以降1週間の予定の確認',
            'data_source_id' => 'calendar-source',
            'date_property' => 'Date',
            'status_property' => '',
            'genre_property' => 'ジャンル',
            'lookback_days' => 0,
            'lookahead_days' => 7,
            'include_active_ranges' => true,
            'exclude_statuses' => [],
            'filter_property_ids' => [],
        ];

        $command = new DailyReportCommand(
            $config,
            new StubNotionClient([
                $this->calendarPageWithEnd('夏休み', '2026-07-18', '2026-08-17', '学校'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-07-28']);
        ob_end_clean();

        self::assertSame(0, $exitCode);
        $report = (string) $slack->sentText;
        self::assertStringContainsString('夏休み（11日目／8月17日まで）', $report);
        self::assertStringContainsString('明日 07/29（水）', $report);
        self::assertStringContainsString('夏休み（12日目／8月17日まで）', $report);
        self::assertStringContainsString('あさって 07/30（木）', $report);
        self::assertStringContainsString('夏休み（13日目／8月17日まで）', $report);
        self::assertStringContainsString('08/04（火）', $report);
        self::assertStringContainsString('夏休み（18日目／8月17日まで）', $report);
        self::assertStringNotContainsString('07/18（土）', $report);
        self::assertSame(8, substr_count($report, '夏休み（'));
        self::assertStringContainsString(
            '"date_filter":{"property":"Date","on_or_before":"2026-08-04"}',
            (string) file_get_contents($logPath)
        );
    }

    public function testInvalidDateReturnsNonZeroExitCode(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';

        $command = new DailyReportCommand(
            $this->config(),
            new StubNotionClient([]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=bad-date']);
        ob_end_clean();

        self::assertSame(1, $exitCode);
    }

    public function testProcessesMultipleSourcesAndSendsSlackReport(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->multiSourceConfig(),
            new StubNotionClient([
                'source-1' => [
                    $this->page('Today task', '2026-04-16', '未着手'),
                ],
                'source-2' => [
                    $this->page('Meeting prep', '2026-04-18', null),
                ],
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('今日の予定', $report);
        self::assertStringContainsString('Today task', $report);
        self::assertStringContainsString('以降の予定', $report);
        self::assertStringContainsString('Meeting prep', $report);
    }

    public function testQueriesAndRendersAvailableHealthSourcesWhileSkippingFailures(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();
        $openAI = new StubOpenAIClient('健康データを確認しました。');
        $config = $this->config();
        $config['openai'] = ['enabled' => true];
        $config['sources'][] = [
            'name' => '体重',
            'role' => '直近の体重記録の確認',
            'data_source_id' => 'weight-source',
            'date_property' => '日付',
            'status_property' => '',
            'lookback_days' => 0,
            'lookahead_days' => 0,
            'exclude_statuses' => [],
            'health_metric' => 'weight',
            'number_properties' => ['weight' => '体重'],
            'latest_results' => 1,
        ];
        $config['sources'][] = [
            'name' => '歩数',
            'role' => '直近の歩数記録の確認',
            'data_source_id' => 'steps-source',
            'date_property' => '日付',
            'status_property' => '',
            'lookback_days' => 0,
            'lookahead_days' => 0,
            'exclude_statuses' => [],
            'health_metric' => 'steps',
            'number_properties' => ['steps' => '歩数'],
            'latest_results' => 1,
        ];
        $config['sources'][] = [
            'name' => 'バイタル',
            'role' => '直近のバイタル記録の確認',
            'data_source_id' => 'vital-source',
            'date_property' => '日付',
            'status_property' => '',
            'lookback_days' => 0,
            'lookahead_days' => 0,
            'exclude_statuses' => [],
            'health_metric' => 'vital',
            'number_properties' => ['systolic' => '収縮期', 'diastolic' => '拡張期', 'pulse' => '脈拍'],
            'latest_results' => 1,
        ];
        $notion = new StubNotionClient([
            'source-id' => [$this->page('Today task', '2026-08-12', '未着手')],
            'weight-source' => [
                $this->healthPage('2026-08-11T07:16:00+07:00', ['体重' => 73.25]),
                $this->healthPage('2026-08-10T07:03:00+07:00', ['体重' => 73.2]),
                $this->healthPage('2026-08-09T08:32:00+07:00', ['体重' => 73.5]),
                $this->healthPage('2026-08-08T07:00:00+07:00', ['体重' => 74]),
            ],
            'steps-source' => [],
            'vital-source' => new RuntimeException('Vital source failed'),
        ]);

        $command = new DailyReportCommand(
            $config,
            $notion,
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack,
            $openAI
        );

        self::assertSame(0, $command->run(['daily_report.php', '--date=2026-08-12']));
        $report = (string) $slack->sentText;
        self::assertStringContainsString(str_starts_with($report, '[') ? '健康' : '健康', $report);
        self::assertStringContainsString('8月11日 07:16｜73.25kg', $report);
        self::assertStringNotContainsString("\n歩数\n", str_replace("\r\n", "\n", $report));
        self::assertStringNotContainsString("\nバイタル\n", str_replace("\r\n", "\n", $report));
        self::assertStringNotContainsString('73.25', $openAI->receivedSchedule);
        self::assertStringNotContainsString('健康', $openAI->receivedSchedule);

        $weightQuery = array_values(array_filter(
            $notion->queries,
            static fn (array $query): bool => $query['data_source_id'] === 'weight-source'
        ))[0];
        self::assertSame(1, $weightQuery['max_results']);
        self::assertSame('2026-08-12', $weightQuery['filter']['and'][0]['date']['on_or_before']);
        self::assertSame(['is_not_empty' => true], $weightQuery['filter']['and'][1]['number']);
        self::assertSame('descending', $weightQuery['sorts'][0]['direction']);
        self::assertSame('created_time', $weightQuery['sorts'][1]['timestamp']);
        self::assertStringContainsString('source_processing_failed', (string) file_get_contents($logPath));
    }

    public function testContinuesWhenOneSourceFails(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->multiSourceConfig(),
            new StubNotionClient([
                'source-1' => new RuntimeException('Source failed'),
                'source-2' => [
                    $this->page('Meeting prep', '2026-04-18', null),
                ],
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('Meeting prep', $report);
        self::assertStringNotContainsString('Source failed', $report);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('source_processing_failed', $log);
        self::assertStringContainsString('source_processing_complete', $log);
        self::assertStringContainsString('"successful_source_count":1', $log);
        self::assertStringContainsString('"failed_source_count":1', $log);
        self::assertStringContainsString('"classification_counts"', $log);
    }

    public function testRendersStructuredPhpReportWithProjectsCalendarAndHoliday(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->structuredConfig(),
            new StubNotionClient([
                'todo-source' => [
                    $this->pageWithProject('決済確認', '2026-04-17T09:30:00+07:00', '未着手', '決済システム'),
                ],
                'task-source' => [
                    $this->projectTaskPage('楽天ペイ表示確認', '2026-04-17', 'Testing', '楽天ペイV2'),
                    $this->projectTaskPage('決済追加確認', '2026-04-17', 'Testing', '決済システム'),
                    $this->projectTaskPage('来週の確認', '2026-04-20T10:00:00+07:00', 'Testing', '決済システム'),
                ],
                'calendar-source' => [
                    $this->calendarPageWithEnd('MTG K&G', '2026-04-20T10:00:00+07:00', '2026-04-20T11:00:00+07:00', '仕事'),
                    $this->calendarPage('委員会活動', '2026-04-20T16:00:00+07:00', '学校'),
                    $this->calendarPage('ベトナム暦的吉日', '2026-04-21', '祝日'),
                ],
                'identity-source' => [
                    $this->identityDocumentPage('在留カード', '2026-05-01', '有効'),
                ],
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-17']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('今日の予定', $report);
        self::assertStringNotContainsString('時間｜予定｜分類', $report);
        self::assertStringContainsString('09:30*  <https://notion.example/%E6%B1%BA%E6%B8%88%E7%A2%BA%E8%AA%8D|決済確認>' . "\n決済システム", $report);
        self::assertStringContainsString('本日期限', $report);
        self::assertStringContainsString('決済追加確認>' . "\n決済システム", $report);
        self::assertStringContainsString('楽天ペイV2', $report);
        self::assertStringContainsString('楽天ペイ表示確認>' . "\n楽天ペイV2", $report);
        self::assertStringContainsString('以降の予定', $report);
        self::assertStringContainsString('・*10:00*  <https://notion.example/%E6%9D%A5%E9%80%B1%E3%81%AE%E7%A2%BA%E8%AA%8D|来週の確認>' . "\n決済システム", $report);
        self::assertStringContainsString('・*10:00 - 11:00*  <https://notion.example/MTG%20K%26G|MTG K&amp;G>', $report);
        self::assertStringNotContainsString('MTG K&G｜その他', $report);
        self::assertStringContainsString('・*16:00*  <https://notion.example/%E5%A7%94%E5%93%A1%E4%BC%9A%E6%B4%BB%E5%8B%95|委員会活動>' . "\n学校", $report);
        self::assertStringContainsString('その他', $report);
        self::assertStringNotContainsString('  以下の通り祝日があります。', $report);
        self::assertStringContainsString('・<https://notion.example/%E3%83%99%E3%83%88%E3%83%8A%E3%83%A0%E6%9A%A6%E7%9A%84%E5%90%89%E6%97%A5|ベトナム暦的吉日>', $report);
        self::assertStringNotContainsString('ベトナム暦的吉日｜祝日', $report);
        self::assertStringContainsString('身分証明書の有効期限', $report);
        self::assertStringContainsString('・<https://notion.example/%E5%9C%A8%E7%95%99%E3%82%AB%E3%83%BC%E3%83%89|在留カード>', $report);
        self::assertStringNotContainsString('在留カード｜身分証明書', $report);
        self::assertSame(1, substr_count($report, '在留カード'));
        self::assertStringContainsString('https://notion.example', $report);
    }

    public function testRendersTodayChildLunchInOtherTopics(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->childLunchConfig(),
            new StubNotionClient([
                'child-lunch-source' => [
                    $this->childLunchPage('牛めし（A券：牛めし）', '2026-05-11', '月', 'S', 'つゆだく、ネギ抜き'),
                    $this->childLunchPage('', '2026-05-11', '月', '', ''),
                    $this->childLunchPage('カレー', '2026-05-12', '火', 'M', ''),
                ],
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-05-11']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('その他', $report);
        self::assertStringContainsString(
            '子どものお弁当：牛めし（A券：牛めし） [S] つゆだく、ネギ抜き',
            $report
        );
        self::assertStringNotContainsString('05/11（月） 牛めし', $report);
        self::assertSame(1, substr_count($report, '子どものお弁当：'));
        self::assertStringNotContainsString('カレー', $report);
    }

    public function testHidesOnlyKimuraTotalAcrossAllReportOutputs(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        foreach ([
            ['RAMEN KIMURA', '合計金額: 80,000 VND', ''],
            ['RAMEN KIMURA', '合計金額: 160,000 VND、数量: 2', '数量: 2'],
            ['RAMEN KIMURA', '合計金額: 80,000đ、辛さ控えめ', '辛さ控えめ'],
            ['RAMEN KIMURA', '合計金額: 160,000 VND、数量: 2、ネギ抜き', '数量: 2、ネギ抜き'],
            ['RAMEN KIMURA', 'ネギ抜き', 'ネギ抜き'],
            ['RAMEN KIMURA', '', ''],
            ['松屋', '合計金額: 80,000 VND、数量: 2', '合計金額: 80,000 VND、数量: 2'],
            [null, '合計金額: 80,000 VND', '合計金額: 80,000 VND'],
        ] as [$shop, $note, $expectedNote]) {
            $page = $this->childLunchPage('チャーハン唐揚げ弁当', '2026-05-11', '月', 'M', $note);
            if ($shop !== null) {
                $page['properties']['お店'] = ['type' => 'select', 'select' => ['name' => $shop]];
            }
            $notion = new StubNotionClient(['child-lunch-source' => [$page]]);
            $slack = new StubSlackNotifier();
            $mail = new StubMailNotifier();
            $openai = new StubOpenAIClient('今日の予定を確認してください。');
            $config = $this->childLunchConfig();
            $config['openai'] = ['enabled' => true];
            $config['notion_report'] = ['enabled' => true, 'data_source_id' => 'report-source-id'];
            $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
            $command = new DailyReportCommand(
                $config,
                $notion,
                new PropertyExtractor($timezone),
                new DateFilter($timezone),
                new ReportBuilder($timezone),
                new Logger($logPath, $timezone),
                $timezone,
                false,
                $slack,
                $openai,
                $mail
            );

            self::assertSame(0, $command->run(['daily_report.php', '--date=2026-05-11']));
            self::assertCount(1, $notion->createdPages);
            self::assertSame('', $openai->receivedSchedule);
            $expected = '子どものお弁当：チャーハン唐揚げ弁当 [M]'
                . ($expectedNote === '' ? '' : ' ' . $expectedNote);
            foreach ([
                $slack->sentText,
                $mail->sentBody,
                $mail->sentPlainBody,
                json_encode($notion->createdPages[0]['children'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ] as $report) {
                self::assertStringContainsString($expected, $report);
                if ($shop === 'RAMEN KIMURA') {
                    self::assertStringNotContainsString('合計金額', $report);
                    self::assertStringNotContainsString('80,000', $report);
                    self::assertStringNotContainsString('160,000', $report);
                }
            }
        }
    }

    public function testReportsUnusedChildLunchEvenWhenNameIsUnordered(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->childLunchConfig(),
            new StubNotionClient([
                'child-lunch-source' => [
                    $this->childLunchPage('未注文', '2026-05-11', '月', '', '', '利用しない'),
                ],
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-05-11']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('お弁当は利用しません。', $report);
        self::assertStringNotContainsString('今日の子供のお弁当は「未注文」です。', $report);
    }

    public function testResolvesRelationProjectTitlesForGrouping(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->structuredConfig(),
            new StubNotionClient(
                [
                    'todo-source' => [],
                    'task-source' => [
                        $this->projectTaskPageWithRelation('楽天ペイ表示確認', '2026-04-17', 'Testing', 'project-page-id'),
                    ],
                    'calendar-source' => [],
                    'identity-source' => [],
                ],
                [
                    'project-page-id' => $this->relatedPage('楽天ペイV2'),
                ]
            ),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-17']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('本日期限', $report);
        self::assertStringContainsString('楽天ペイ表示確認>' . "\n楽天ペイV2", $report);
        self::assertStringNotContainsString('楽天ペイ表示確認｜その他', $report);
    }

    public function testDeterminesSourceTypeOnlyFromSourceName(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-17', $timezone);
        $builder = new ReportBuilder($timezone);

        $items = $builder->classifyAndSort([
            $this->extractedItem('Exact todo', '2026-04-17', 'ToDo', 'unrelated role', '2026-04-17T09:00:00+07:00'),
            $this->extractedItem('Role-only todo', '2026-04-17', '別ソース', '今日やるべき作業の確認', '2026-04-17T10:00:00+07:00'),
            $this->extractedItem('Exact project task', '2026-04-17', '各案件のタスク', 'unrelated role', '2026-04-17'),
            $this->extractedItem('Role-only project task', '2026-04-17', '別ソース', '各案件ごとのタスクの確認', '2026-04-17'),
            $this->extractedItem('Role-only identity document', '2026-04-18', '別ソース', '期限切れが迫っている身分証明書の確認', '2026-04-18'),
        ], $today);

        $report = $builder->renderSchedule($items, $today);

        self::assertStringStartsWith('2026年04月17日（金）' . PHP_EOL, $report);
        self::assertStringContainsString('09:00  Exact todo', $report);
        self::assertStringNotContainsString('Role-only todo', $report);
        self::assertStringContainsString('・Exact project task', $report);
        self::assertStringNotContainsString('Role-only project task', $report);
        self::assertStringContainsString('・Role-only identity document', $report);
        self::assertStringNotContainsString('Role-only identity document｜身分証明書', $report);
    }

    public function testRendersUnusedChildLunchAcrossAllReportFormats(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-05-11', $timezone);
        $builder = new ReportBuilder($timezone);
        $childLunch = $this->extractedItem(
            '未注文',
            '2026-05-11',
            '子供のお弁当',
            '今日の子供のお弁当の献立確認',
            '2026-05-11'
        );
        $childLunch['status'] = '利用しない';

        $items = $builder->classifyAndSort([$childLunch], $today);
        $reports = [
            $builder->renderSchedule($items, $today),
            $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_SLACK),
            $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_HTML),
            json_encode(
                $builder->renderNotionBlocks(null, $items, $today),
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ),
        ];

        foreach ($reports as $report) {
            self::assertStringContainsString('お弁当は利用しません。', $report);
            self::assertStringNotContainsString('今日の子供のお弁当は「未注文」です。', $report);
        }
    }

    public function testRendersRelativeDateGroupLabelsForUpcomingAndOtherTopics(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-22', $timezone);
        $builder = new ReportBuilder($timezone);

        $holiday = $this->extractedItem('昭和の日', '2026-04-29', 'カレンダー', '今日以降1週間の予定の確認', '2026-04-29');
        $holiday['genre'] = '祝日';

        $items = $builder->classifyAndSort([
            $this->extractedItem('楽天ペイ未契約店舗の表示確認', '2026-04-23', 'ToDo', '今日やるべき作業の確認', '2026-04-23T18:00:00+07:00'),
            $this->extractedItem('Notion 新機能紹介ウェビナー', '2026-04-24', 'カレンダー', '今日以降1週間の予定の確認', '2026-04-24T10:00:00+07:00'),
            $holiday,
            $this->extractedItem('TECHCOMBANK(Debid Card)', '2026-06-01', '身分証明書', '期限切れが迫っている身分証明書の確認', '2026-06-01'),
        ], $today);

        $report = $builder->renderSchedule($items, $today);

        self::assertStringNotContainsString('明日の時間付き予定', $report);
        self::assertStringNotContainsString('時間｜予定｜分類', $report);
        self::assertStringContainsString('18:00  楽天ペイ未契約店舗の表示確認', $report);
        self::assertStringContainsString('以降の予定', $report);
        self::assertStringContainsString('明日 04/23（木）', $report);
        self::assertStringContainsString('あさって 04/24（金）', $report);
        self::assertStringContainsString('・10:00  Notion 新機能紹介ウェビナー', $report);
        self::assertStringContainsString('04/29（水）', $report);
        self::assertStringNotContainsString('7日後', $report);
        self::assertStringContainsString('・昭和の日', $report);
        self::assertStringNotContainsString('昭和の日｜祝日', $report);
        self::assertStringContainsString('その他', $report);
        self::assertStringContainsString('身分証明書の有効期限', $report);
        self::assertStringContainsString('06/01（月） あと40日', $report);
        self::assertStringContainsString('・TECHCOMBANK(Debid Card)', $report);
        self::assertStringNotContainsString('TECHCOMBANK(Debid Card)｜身分証明書', $report);
    }

    public function testRendersUpcomingBirthdayOnlyInOtherTopics(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-07-16', $timezone);
        $builder = new ReportBuilder($timezone);
        $birthday = $this->extractedItem('Nguyen Van A', '2026-07-17', '誕生日', '誕生日確認', '2026-07-17');
        $birthday['extra'] = ['birthdate' => '1990-07-17', 'age' => '36'];

        $report = $builder->renderSchedule($builder->classifyAndSort([$birthday], $today), $today);
        $normalizedReport = str_replace(["\r\n", "\r"], "\n", $report);

        self::assertStringContainsString('その他', $report);
        self::assertStringNotContainsString('健康', $report);
        self::assertStringContainsString("・誕生日：Nguyen Van A｜1990年07月17日｜36歳", $normalizedReport);
        self::assertSame(1, substr_count($report, 'Nguyen Van A'));
    }

    public function testRendersLatestHealthMeasurementsBeforeOtherTopicsInAllFormats(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-08-12', $timezone);
        $builder = new ReportBuilder($timezone);

        $weights = [];
        foreach ([
            ['2026-08-08T07:00:00+07:00', 74.0],
            ['2026-08-09T08:32:00+07:00', 73.5],
            ['2026-08-10T07:03:00+07:00', 73.2],
            ['2026-08-11T07:16:00+07:00', 73.25],
        ] as [$date, $value]) {
            $item = $this->extractedItem('体重', substr($date, 0, 10), '体重', '体重確認', $date);
            $item['health_metric'] = 'weight';
            $item['numbers'] = ['weight' => $value];
            $weights[] = $item;
        }

        $steps = $this->extractedItem('歩数', '2026-08-11', '歩数', '歩数確認', '2026-08-11T00:00:00+07:00');
        $steps['health_metric'] = 'steps';
        $steps['numbers'] = ['steps' => 4275];

        $vitalMorning = $this->extractedItem('バイタル', '2026-08-11', 'バイタル', 'バイタル確認', '2026-08-11T07:13:00+07:00');
        $vitalMorning['health_metric'] = 'vital';
        $vitalMorning['numbers'] = ['systolic' => 118, 'diastolic' => 78, 'pulse' => 0];
        $vitalNight = $this->extractedItem('バイタル', '2026-08-11', 'バイタル', 'バイタル確認', '2026-08-11T21:11:00+07:00');
        $vitalNight['health_metric'] = 'vital';
        $vitalNight['numbers'] = ['systolic' => 120, 'diastolic' => 80, 'pulse' => 70];

        $birthday = $this->extractedItem('Nguyen Van A', '2026-08-13', '誕生日', '誕生日確認', '2026-08-13');
        $birthday['extra'] = ['birthdate' => '1990-08-13', 'age' => '36'];
        $items = $builder->classifyAndSort([
            ...$weights,
            $steps,
            $vitalMorning,
            $vitalNight,
            $birthday,
        ], $today);

        $reports = [
            $builder->renderSchedule($items, $today),
            $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_SLACK),
            $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_HTML),
            json_encode(
                $builder->renderNotionBlocks(null, $items, $today),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
        ];

        foreach ($reports as $report) {
            self::assertStringContainsString(str_starts_with($report, '[') ? '健康' : '健康', $report);
            self::assertStringContainsString('8月11日 07:16｜73.25kg', $report);
            self::assertStringNotContainsString('8月10日 07:03｜73.2kg', $report);
            self::assertStringNotContainsString('8月9日 08:32｜73.5kg', $report);
            self::assertStringNotContainsString('8月8日 07:00｜74kg', $report);
            self::assertStringContainsString('8月11日｜4,275歩', $report);
            self::assertStringContainsString('8月11日 21:11｜120/80mmHg｜脈拍70回/分', $report);
            self::assertStringNotContainsString('8月11日 07:13｜118/78mmHg｜脈拍0回/分', $report);
            self::assertMatchesRegularExpression('/今日の予定.*以降の予定.*健康.*その他.*案件動向/us', $report);
        }
    }

    public function testRendersNotionPageLinksForSlackAndHtmlMail(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-22', $timezone);
        $builder = new ReportBuilder($timezone);

        $linked = $this->extractedItem('確認 & <連絡>', '2026-04-22', 'ToDo', '今日やるべき作業の確認', '2026-04-22T09:00:00+07:00');
        $linked['url'] = 'https://notion.example/page?a=1&b=2';
        $plain = $this->extractedItem('URLなし', '2026-04-22', 'ToDo', '今日やるべき作業の確認', '2026-04-22T10:00:00+07:00');
        $items = $builder->classifyAndSort([$linked, $plain], $today);

        $textReport = $builder->renderSchedule($items, $today);
        $slackReport = $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_SLACK);
        $htmlReport = $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_HTML);

        self::assertStringContainsString('09:00  確認 & <連絡>', $textReport);
        self::assertStringContainsString('09:00*  <https://notion.example/page?a=1&b=2|確認 &amp; &lt;連絡&gt;>', $slackReport);
        self::assertStringContainsString(
            '<a href="https://notion.example/page?a=1&amp;b=2">確認 &amp; &lt;連絡&gt;</a>',
            $htmlReport
        );
        self::assertStringContainsString('10:00*  URLなし', $slackReport);
        self::assertStringContainsString('URLなし</li>', $htmlReport);
    }

    public function testRendersActiveMultiDayScheduleWithProgressAndEndDate(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-07-20', $timezone);
        $builder = new ReportBuilder($timezone);
        $vacation = $this->extractedItem('夏休み', '2026-07-18', 'カレンダー', '今日以降1週間の予定の確認', '2026-07-18');
        $vacation['date_end'] = '2026-07-27T00:00:00+07:00';
        $vacation['report_window_end'] = '2026-07-27';

        $items = $builder->classifyAndSort([$vacation], $today);
        $textReport = $builder->renderSchedule($items, $today);
        $slackReport = $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_SLACK);
        $htmlReport = $builder->renderSchedule($items, $today, ReportBuilder::FORMAT_HTML);
        $notionBlocks = $builder->renderNotionBlocks(null, $items, $today);

        self::assertSame('today', $items[0]['classification']);
        foreach ([
            $textReport,
            $slackReport,
            $htmlReport,
            json_encode($notionBlocks, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ] as $report) {
            self::assertSame(1, substr_count($report, '夏休み（3日目／7月27日まで）'));
            self::assertSame(1, substr_count($report, '夏休み（4日目／7月27日まで）'));
            self::assertSame(1, substr_count($report, '夏休み（最終日／7月27日まで）'));
            self::assertStringNotContainsString('07/18（土）', $report);
        }
    }

    public function testRendersReadableNotionBlocksWithoutDividers(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-22', $tz);
        $builder = new ReportBuilder($tz);
        $task = $this->extractedItem('確認 & <連絡>', '2026-04-22', 'ToDo', '確認', '2026-04-22T09:00:00+07:00');
        $task['url'] = 'https://notion.example/task';
        $task['project'] = '案件A';
        $tomorrow = $task;
        $tomorrow['title'] = '明日の予定';
        $tomorrow['date'] = '2026-04-23';
        $tomorrow['date_start'] = '2026-04-23T18:00:00+07:00';
        $deadline = $task;
        $deadline['title'] = '期限タスク';
        $deadline['source_name'] = '各案件のタスク';
        $blocks = $builder->renderNotionBlocks(null, $builder->classifyAndSort([$task, $tomorrow, $deadline], $today), $today);
        self::assertSame(['今日の予定', '以降の予定', '案件動向'], array_map(static fn (array $block): string => $block['callout']['rich_text'][0]['text']['content'], $blocks));
        foreach ($blocks as $block) {
            self::assertSame('callout', $block['type']);
            self::assertArrayNotHasKey('icon', $block['callout']);
            self::assertSame('default', $block['callout']['color']);
        }
        $rich = $blocks[0]['callout']['children'][0]['bulleted_list_item']['rich_text'];
        self::assertSame('09:00  ', $rich[0]['text']['content']);
        self::assertTrue($rich[0]['annotations']['bold']);
        self::assertSame('確認 & <連絡>', $rich[1]['text']['content']);
        self::assertSame(['url' => $task['url']], $rich[1]['text']['link']);
        self::assertSame("\n案件A", $rich[2]['text']['content']);
        self::assertSame('gray', $rich[2]['annotations']['color']);
        self::assertNull($rich[2]['text']['link']);
        $json = json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        self::assertSame(1, substr_count($json, '明日の予定'));
        self::assertStringContainsString('明日 04/23（木）', $json);
        self::assertStringContainsString('本日期限', $json);
        self::assertStringContainsString('期限タスク', $json);
        foreach (['今日の要点', '明日の時間付き予定', '近日確認', '"type":"table"', '"type":"divider"'] as $removed) {
            self::assertStringNotContainsString($removed, $json);
        }
    }

    public function testRendersLongNotionTitlesAndGroupsWithoutLosingLinksOrUtf8(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-22', $tz);
        $builder = new ReportBuilder($tz);
        $title = str_repeat('長い日本語のタスク名', 100);
        $group = str_repeat('長い分類名', 150);
        foreach ([null, 'https://notion.example/long-title'] as $url) {
            $item = $this->extractedItem($title, '2026-04-21', 'ToDo', '確認', '2026-04-21T09:00:00+07:00');
            $item['date_end'] = '2026-04-22T18:00:00+07:00';
            $item['date_end_has_time'] = true;
            $item['project'] = $group;
            $item['url'] = $url;
            $blocks = $builder->renderNotionBlocks(null, $builder->classifyAndSort([$item], $today), $today);
            $rich = $blocks[0]['callout']['children'][0]['bulleted_list_item']['rich_text'];
            $actualTitle = $actualGroup = '';
            foreach ($rich as $fragment) {
                self::assertLessThanOrEqual(1800, strlen($fragment['text']['content']));
                if (($fragment['annotations']['bold'] ?? false) === true) {
                    continue;
                }
                if (($fragment['annotations']['color'] ?? '') === 'gray') {
                    $actualGroup .= $fragment['text']['content'];
                    self::assertNull($fragment['text']['link']);
                } else {
                    $actualTitle .= $fragment['text']['content'];
                    self::assertSame($url === null ? null : ['url' => $url], $fragment['text']['link']);
                }
            }
            self::assertSame($title . '（最終日／4月22日まで）', $actualTitle);
            self::assertSame("\n" . $group, $actualGroup);
            self::assertIsString(json_encode($blocks, JSON_THROW_ON_ERROR));
        }
    }

    public function testBoundsNotionRichTextWithoutDroppingTextOrAnnotations(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-09-15', $tz);
        $builder = new ReportBuilder($tz);
        foreach ([[99, ''], [99, '学校'], [100, '学校'], [50, str_repeat('い', 30000)], [100, str_repeat('い', 59400)]] as [$count, $group]) {
            $title = str_repeat('あ', 600 * $count);
            $item = $this->extractedItem($title, '2026-09-15', 'ToDo', '確認', '2026-09-15T09:00:00+07:00');
            $item['project'] = $group;
            $item['url'] = 'https://notion.example/long';
            $blocks = $builder->renderNotionBlocks(null, $builder->classifyAndSort([$item], $today), $today);
            $actualTitle = $actualGroup = '';
            $times = 0;
            foreach ($blocks[0]['callout']['children'] as $row) {
                $rich = $row[$row['type']]['rich_text'];
                self::assertLessThanOrEqual(100, count($rich));
                foreach ($rich as $fragment) {
                    self::assertLessThanOrEqual(1800, strlen($fragment['text']['content']));
                    if (($fragment['annotations']['bold'] ?? false) === true) {
                        $times++;
                    } elseif (($fragment['annotations']['color'] ?? '') === 'gray') {
                        $actualGroup .= $fragment['text']['content'];
                        self::assertNull($fragment['text']['link']);
                    } else {
                        $actualTitle .= $fragment['text']['content'];
                        self::assertSame(['url' => $item['url']], $fragment['text']['link']);
                    }
                }
            }
            self::assertSame(1, $times);
            self::assertSame($title, $actualTitle);
            self::assertSame($group === '' ? '' : "\n" . $group, $actualGroup);
            self::assertIsString(json_encode($blocks, JSON_THROW_ON_ERROR));
        }
    }

    public function testSplitsNotionCalloutsWhenRowsExceedChildLimit(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-09-15', $tz);
        $builder = new ReportBuilder($tz);
        foreach ([['ToDo', '2026-09-15'], ['各案件のタスク', '2026-09-15'], ['ToDo', '2026-09-16'], ['カレンダー', '2026-09-17']] as [$source, $date]) {
            $items = [];
            for ($i = 0; $i < 99; $i++) {
                $items[] = $this->extractedItem(sprintf('予定%03d', $i), $date, $source, '確認', $date . 'T08:00:00+07:00');
            }
            $item = $this->extractedItem(str_repeat('あ', 60000), $date, $source, '確認', $date . 'T09:00:00+07:00');
            $item['project'] = str_repeat('い', 30000);
            $items[] = $item;
            $items[] = $this->extractedItem('次の予定', $date, $source, '確認', $date . 'T10:00:00+07:00');
            $blocks = $builder->renderNotionBlocks(null, $builder->classifyAndSort($items, $today), $today);
            foreach ($blocks as $block) {
                self::assertLessThanOrEqual(100, count($block['callout']['children']));
                foreach ($block['callout']['children'] as $row) {
                    self::assertLessThanOrEqual(100, count($row[$row['type']]['rich_text']));
                }
            }
            $json = json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            self::assertStringContainsString('（続き）', $json);
            self::assertSame(1, substr_count($json, '次の予定'));
            $titleCount = $groupCount = 0;
            foreach ($blocks as $block) {
                foreach ($block['callout']['children'] as $row) {
                    foreach ($row[$row['type']]['rich_text'] as $fragment) {
                        $content = ltrim($fragment['text']['content'], "\n");
                        $titleCount += preg_match('/^あ+$/u', $content) ? substr_count($content, 'あ') : 0;
                        $groupCount += preg_match('/^い+$/u', $content) ? substr_count($content, 'い') : 0;
                    }
                }
            }
            self::assertSame(60000, $titleCount);
            self::assertSame(30000, $groupCount);
        }
    }

    public function testRendersNotionSchoolAndHiddenGroupsAndUntimedDeadline(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-22', $tz);
        $builder = new ReportBuilder($tz);
        foreach ([['カレンダー', '学校', '', '2026-04-22T16:30:00+07:00', '学校'], ['カレンダー', '生活', '', '2026-04-22T16:30:00+07:00', null], ['ToDo', '', '', '2026-04-22T16:30:00+07:00', null], ['各案件のタスク', '', '案件A', '2026-04-22', '案件A']] as [$source, $genre, $project, $start, $group]) {
            $item = $this->extractedItem('確認する予定', '2026-04-22', $source, '確認', $start);
            $item['genre'] = $genre;
            $item['project'] = $project;
            $blocks = $builder->renderNotionBlocks(null, $builder->classifyAndSort([$item], $today), $today);
            $rows = array_values(array_filter($blocks[0]['callout']['children'], static fn (array $row): bool => $row['type'] === 'bulleted_list_item'));
            self::assertCount(1, $rows);
            $rich = $rows[0]['bulleted_list_item']['rich_text'];
            $text = implode('', array_column(array_column($rich, 'text'), 'content'));
            self::assertSame((str_contains($start, 'T') ? '16:30  ' : '') . '確認する予定' . ($group === null ? '' : "\n" . $group), $text);
            foreach ($rich as $fragment) {
                self::assertNull($fragment['text']['link']);
            }
        }
    }

    public function testRendersNotionEmptySectionsAsBulletedNoMatchMessage(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-04-22', $tz);
        $builder = new ReportBuilder($tz);
        $blocks = $builder->renderNotionBlocks(null, [], $today);
        self::assertCount(3, $blocks);
        self::assertSame('該当なし', $blocks[0]['callout']['children'][0]['bulleted_list_item']['rich_text'][0]['text']['content']);
        self::assertSame('以降の予定', $blocks[1]['callout']['rich_text'][0]['text']['content']);
        self::assertSame('該当なし', $blocks[1]['callout']['children'][0]['bulleted_list_item']['rich_text'][0]['text']['content']);
        self::assertSame('案件動向', $blocks[2]['callout']['rich_text'][0]['text']['content']);
    }

    public function testSharesProjectTrendsAcrossDeliveryChannelsRegardlessOfNotionSwitch(): void
    {
        foreach ([[false, false], [true, false], [false, true]] as [$notionEnabled, $failAi]) {
            $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
            $config = $this->config();
            $config['notion_report'] = ['enabled' => $notionEnabled, 'data_source_id' => 'report'];
            $config['meeting_notes'] = ['name' => '議事録', 'role' => '案件動向', 'data_source_id' => 'meetings', 'date_property' => 'Created', 'project_property' => 'Project', 'title_property' => 'Name'];
            $notion = new StubNotionClient(['source-id' => [$this->page('Today task', '2026-04-16', '未着手')], 'meetings' => [[
                'id' => 'meeting', 'url' => 'https://notion.example/meeting', 'properties' => [
                    'Name' => ['type' => 'title', 'title' => [['plain_text' => '2026年4月15日 共有会']]],
                    'Created' => ['type' => 'created_time', 'created_time' => '2026-04-15T00:00:00Z'],
                ],
            ]]]);
            $task = 'リリース予定（承認待ち）。';
            $notion->blockChildren['meeting'] = [
                ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '表の前で案件Bは4月17日にレビュー予定。']]]],
                ...MeetingTableFixture::blocks([['4月16日', '案件A', $task, '田中']]),
                ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '表の後で案件Cは4月18日に移行予定。']]]],
            ];
            $openai = $failAi ? new FailingOpenAIClient() : new StubOpenAIClient('retired highlight', [[
                'source_id' => 'meeting', 'row_id' => 1,
            ]]);
            $slack = new StubSlackNotifier();
            $mail = new StubMailNotifier();
            $command = new DailyReportCommand($config, $notion, new PropertyExtractor($tz), new DateFilter($tz), new ReportBuilder($tz), new Logger(sys_get_temp_dir() . '/shared-report-test.log', $tz), $tz, false, $slack, $openai, $mail);
            self::assertSame(0, $command->run(['daily_report.php', '--date=2026-04-16']));
            foreach ([$slack->sentText, $mail->sentBody, $mail->sentPlainBody] as $report) {
                self::assertStringContainsString('今日の予定', $report);
                self::assertStringContainsString('案件動向', $report);
                self::assertStringContainsString('以降の予定', $report);
                self::assertStringContainsString('Today task', $report);
                self::assertStringNotContainsString('今日の要点', $report);
                self::assertStringNotContainsString('明日の時間付き予定', $report);
                if ($failAi) {
                    self::assertStringContainsString('要約を取得できませんでした。', $report);
                } else {
                    self::assertStringContainsString('案件A', $report);
                    self::assertStringContainsString('4/16｜' . $task, $report);
                    self::assertStringContainsString('https://notion.example/meeting', $report);
                }
            }
            if (!$failAi) {
                self::assertSame(1, $openai->trendCalls);
                self::assertSame('', $openai->receivedSchedule);
                $input = json_decode($openai->receivedProjectTrends, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('2026-04-16', $input['report_date']);
                self::assertCount(1, $input['meeting_notes']);
                self::assertSame('meeting', $input['meeting_notes'][0]['source_id']);
                self::assertSame('2026-04-15', $input['meeting_notes'][0]['date']);
                self::assertEquals([[
                    'row_id' => 1, 'due' => '4月16日', 'project' => '案件A', 'task' => $task, 'assignee' => '田中',
                ]], $input['meeting_notes'][0]['rows']);
                self::assertStringNotContainsString('表の前', $openai->receivedProjectTrends);
                self::assertStringNotContainsString('表の後', $openai->receivedProjectTrends);
                self::assertStringNotContainsString('Today task', $openai->receivedProjectTrends);
                self::assertStringNotContainsString('https://notion.example/meeting', $openai->receivedProjectTrends);
            }
            self::assertSame('Notion Daily Report 2026-04-16', $mail->sentSubject);
            self::assertCount($notionEnabled ? 1 : 0, $notion->createdPages);
            if ($notionEnabled) {
                self::assertStringContainsString('4/16｜' . $task, $notion->createdPages[0]['markdown']);
            }
        }
    }

    public function testNoTaskScheduleTableSkipsOpenAIAndStillDeliversTheSchedule(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $config = $this->config();
        $config['meeting_notes'] = ['name' => '議事録', 'role' => '案件動向', 'data_source_id' => 'meetings',
            'date_property' => '期限', 'title_property' => 'Name', 'project_property' => 'Project'];
        $notion = new StubNotionClient([
            'source-id' => [$this->page('Today task', '2026-04-16', '未着手')],
            'meetings' => [$this->page('Meeting', '2026-04-15', null)],
        ]);
        $notion->blockChildren['meeting'] = [
            ['type' => 'heading_2', 'heading_2' => ['rich_text' => [['plain_text' => 'Decisions']]]],
            ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '案件Aは4月16日にリリース予定。']]]],
        ];
        $openai = $this->createMock(OpenAIClientInterface::class);
        $openai->method('isConfigured')->willReturn(true);
        $openai->expects(self::never())->method('summarize');
        $openai->expects(self::never())->method('summarizeProjectTrends');
        $slack = new StubSlackNotifier();
        $mail = new StubMailNotifier();
        $command = new DailyReportCommand($config, $notion, new PropertyExtractor($tz), new DateFilter($tz),
            new ReportBuilder($tz), new Logger(sys_get_temp_dir() . '/no-task-table-test.log', $tz), $tz, false, $slack, $openai, $mail);
        self::assertSame(0, $command->run(['daily_report.php', '--date=2026-04-16']));
        foreach ([$slack->sentText, $mail->sentBody, $mail->sentPlainBody] as $report) {
            self::assertStringContainsString('Today task', $report);
            self::assertStringContainsString('今日以降の予定は見つかりませんでした。', $report);
            self::assertStringNotContainsString('リリース予定', $report);
        }
    }

    public function testAggregateMeetingLimitUsesOnlyCompleteTaskTablesAndWarnsAcrossChannels(): void
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $config = $this->config();
        $config['notion_report'] = ['enabled' => true, 'data_source_id' => 'report'];
        $config['meeting_notes'] = ['name' => '議事録', 'role' => '案件動向', 'data_source_id' => 'meetings',
            'date_property' => '期限', 'title_property' => 'Name', 'project_property' => 'Project'];
        $meetings = [];
        foreach (range(1, 10) as $index) {
            $meetings[] = $this->page('Meeting ' . $index, '2026-04-16', null);
        }
        $notion = new StubNotionClient(['source-id' => [$this->page('Today task', '2026-04-16', null)], 'meetings' => $meetings]);
        $rows = [];
        // Seven complete tables fit under the aggregate byte limit, but not the eighth.
        foreach (range(1, 72) as $index) {
            $rows[] = ['4月16日', '案件A', "項目{$index}の確認結果をまとめ、レビュー用の資料をチームに共有する。", '田中'];
        }
        foreach ($meetings as $page) {
            $notion->blockChildren[$page['id']] = MeetingTableFixture::blocks($rows);
        }
        $openai = new StubOpenAIClient('', [['source_id' => 'meeting-1', 'row_id' => 72]]);
        $slack = new StubSlackNotifier();
        $mail = new StubMailNotifier();
        $logPath = tempnam(sys_get_temp_dir(), 'meeting-budget-');
        self::assertIsString($logPath);
        try {
            $command = new DailyReportCommand($config, $notion, new PropertyExtractor($tz), new DateFilter($tz), new ReportBuilder($tz),
                new Logger($logPath, $tz), $tz, false, $slack, $openai, $mail);
            self::assertSame(0, $command->run(['daily_report.php', '--date=2026-04-16']));
            $log = (string) file_get_contents($logPath);
            self::assertStringContainsString('project_trends_budget_exhausted', $log);
            self::assertStringContainsString('project_trends_fetch_complete', $log);
            self::assertStringContainsString('"retained":7', $log);
            self::assertStringContainsString('"skipped_meetings":3', $log);
            self::assertStringNotContainsString('project_trends_meeting_skipped', $log);
            self::assertStringNotContainsString('レビュー用の資料', $log);
        } finally {
            unlink($logPath);
        }
        self::assertSame(1, $openai->trendCalls);
        $sent = json_decode($openai->receivedProjectTrends, true, 512, JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(array_column(array_slice($meetings, 0, 7), 'id'), array_column($sent['meeting_notes'], 'source_id'));
        foreach ($sent['meeting_notes'] as $note) {
            self::assertCount(72, $note['rows']);
        }
        self::assertCount(1, $notion->createdPages);
        foreach ([$slack->sentText, $mail->sentBody, $mail->sentPlainBody, $notion->createdPages[0]['markdown']] as $report) {
            self::assertStringContainsString('4/16｜項目72の確認結果', $report);
            self::assertStringContainsString('処理上限のため、取得できた議事録のみを対象にしました。', $report);
            self::assertStringContainsString('Today task', $report);
        }
    }

    public function testSwitchesDisableOpenAISlackAndMail(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();
        $mail = new StubMailNotifier();
        $openai = new StubOpenAIClient('AI comment should not be used.');
        $config = $this->config();
        $config['openai'] = ['enabled' => false];
        $config['slack'] = ['enabled' => false];
        $config['mail'] = ['enabled' => false];

        $command = new DailyReportCommand(
            $config,
            new StubNotionClient([
                $this->page('Today task', '2026-04-16', '未着手'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack,
            $openai,
            $mail
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertSame('', $openai->receivedSchedule);
        self::assertNull($slack->sentText);
        self::assertNull($mail->sentBody);
        self::assertNull($mail->sentSubject);
    }

    public function testCreatesNotionReportWhenConfigured(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $notion = new StubNotionClient([
            $this->page('Today task', '2026-04-16', '未着手'),
        ]);
        $config = $this->config();
        $config['notion_report'] = [
            'enabled' => true,
            'data_source_id' => 'report-source-id',
            'title_property' => 'レポート名',
            'date_property' => '対象日',
            'run_id_property' => 'Run ID',
        ];

        $command = new DailyReportCommand(
            $config,
            $notion,
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            null,
            new StubOpenAIClient('OpenAIコメント')
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertCount(1, $notion->createdPages);
        self::assertSame('report-source-id', $notion->createdPages[0]['data_source_id']);
        self::assertSame('Notion Daily Report 2026-04-16', $notion->createdPages[0]['properties']['レポート名']['title'][0]['text']['content']);
        self::assertSame('2026-04-16', $notion->createdPages[0]['properties']['対象日']['date']['start']);
        self::assertArrayHasKey('Run ID', $notion->createdPages[0]['properties']);
        self::assertSame('callout', $notion->createdPages[0]['children'][0]['type']);
        self::assertSame('今日の予定', $notion->createdPages[0]['children'][0]['callout']['rich_text'][0]['text']['content']);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('notion_report_created', $log);
        self::assertStringContainsString('"notion_report_status":"sent"', $log);
        self::assertStringContainsString('"notion_report_page_url":"https://notion.example/created-report"', $log);
    }

    public function testContinuesWhenNotionReportCreationFails(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $mail = new StubMailNotifier();
        $config = $this->config();
        $config['notion_report'] = [
            'enabled' => true,
            'data_source_id' => 'report-source-id',
            'title_property' => 'Name',
            'date_property' => 'Date',
        ];

        $command = new DailyReportCommand(
            $config,
            new StubNotionClient(
                [$this->page('Today task', '2026-04-16', '未着手')],
                [],
                new NotionApiException('Notion API request failed: json_encode error: Malformed UTF-8 characters, possibly incorrectly encoded')
            ),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            null,
            null,
            $mail
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertCount(2, $mail->sentMessages);
        self::assertSame('Notion Daily Report failed 2026-04-16', $mail->sentMessages[0]['subject']);
        self::assertStringContainsString('Notionページ作成に失敗しました。', $mail->sentMessages[0]['body']);
        self::assertStringContainsString('exception_class: App\Exception\NotionApiException', $mail->sentMessages[0]['body']);
        self::assertStringContainsString('Malformed UTF-8 characters', $mail->sentMessages[0]['body']);
        self::assertStringContainsString('REPORT_NOTION_DATA_SOURCE_ID: report-source-id', $mail->sentMessages[0]['body']);
        self::assertStringContainsString('notion_block_count:', $mail->sentMessages[0]['body']);
        self::assertStringContainsString('通常のmailレポート送信は継続します。', $mail->sentMessages[0]['body']);
        self::assertSame('Notion Daily Report 2026-04-16', $mail->sentMessages[1]['subject']);
        self::assertStringContainsString('Today task', (string) $mail->sentBody);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('notion_report_failed', $log);
        self::assertStringContainsString('"block_count":', $log);
        self::assertStringContainsString('notion_report_failure_mail_sent', $log);
        self::assertStringContainsString('"notion_report_status":"failed"', $log);
        self::assertStringContainsString('"mail_status":"sent"', $log);
    }

    public function testCompletesWhenNotionReportFailureMailFails(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $config = $this->config();
        $config['notion_report'] = [
            'enabled' => true,
            'data_source_id' => 'report-source-id',
            'title_property' => 'Name',
            'date_property' => 'Date',
        ];

        $command = new DailyReportCommand(
            $config,
            new StubNotionClient(
                [$this->page('Today task', '2026-04-16', '未着手')],
                [],
                new RuntimeException('Notion write failed.')
            ),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            null,
            null,
            new FailingMailNotifier()
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('notion_report_failed', $log);
        self::assertStringContainsString('notion_report_failure_mail_failed', $log);
        self::assertStringContainsString('mail_notification_failed', $log);
        self::assertStringContainsString('"notion_report_status":"failed"', $log);
        self::assertStringContainsString('"mail_status":"failed"', $log);
    }

    public function testNotionReportChunksLongUtf8TextWithoutBreakingJsonEncoding(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $notion = new StubNotionClient([
            $this->page('A' . str_repeat('あ', 700), '2026-04-16', '未着手'),
        ]);
        $config = $this->config();
        $config['notion_report'] = [
            'enabled' => true,
            'data_source_id' => 'report-source-id',
            'title_property' => 'Name',
            'date_property' => 'Date',
        ];

        $command = new DailyReportCommand(
            $config,
            $notion,
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        ob_end_clean();

        self::assertSame(0, $exitCode);
        self::assertCount(1, $notion->createdPages);

        $encoded = json_encode($notion->createdPages[0]['children'], JSON_UNESCAPED_UNICODE);
        self::assertIsString($encoded);
        self::assertNotFalse($encoded);
        self::assertSame(JSON_ERROR_NONE, json_last_error());
        self::assertStringContainsString(str_repeat('あ', 10), $encoded);
    }

    public function testSkipsNotionReportWhenDisabled(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $notion = new StubNotionClient([
            $this->page('Today task', '2026-04-16', '未着手'),
        ]);
        $config = $this->config();
        $config['notion_report'] = [
            'enabled' => false,
            'data_source_id' => 'report-source-id',
        ];

        $command = new DailyReportCommand(
            $config,
            $notion,
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        ob_end_clean();

        self::assertSame(0, $exitCode);
        self::assertSame([], $notion->createdPages);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('notion_report_skipped', $log);
        self::assertStringContainsString('"notion_report_status":"disabled"', $log);
    }

    public function testContinuesMailDeliveryWhenSlackNotificationFails(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $mail = new StubMailNotifier();
        $webhookUrl = 'https://hooks.slack.test/services/test-workspace/test-app/test-secret';
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(500, [], $webhookUrl),
        ]))]);

        $command = new DailyReportCommand(
            $this->config(),
            new StubNotionClient([
                $this->page('Today task', '2026-04-16', '未着手'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            new SlackNotifier($webhookUrl, 10, $client),
            null,
            $mail
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('Today task', (string) $mail->sentBody);
        self::assertSame('Notion Daily Report 2026-04-16', $mail->sentSubject);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('slack_notification_failed', $log);
        self::assertStringContainsString('mail_notification_sent', $log);
        self::assertStringContainsString('"slack_status":"failed"', $log);
        self::assertStringContainsString('"mail_status":"sent"', $log);
        self::assertStringContainsString('Slack notification failed (HTTP 500).', $log);
        self::assertStringNotContainsString('test-secret', $log);
        self::assertStringNotContainsString('hooks.slack.test', $log);
    }

    public function testCompletesWhenMailNotificationFails(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';

        $command = new DailyReportCommand(
            $this->config(),
            new StubNotionClient([
                $this->page('Today task', '2026-04-16', '未着手'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            null,
            null,
            new FailingMailNotifier()
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('mail_notification_failed', $log);
        self::assertStringContainsString('"mail_status":"failed"', $log);
        self::assertStringContainsString('daily_report_end', $log);
    }

    public function testLogsOperationalSummaryForSuccessfulRun(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';

        $command = new DailyReportCommand(
            $this->config(),
            new StubNotionClient([
                $this->page('Today task', '2026-04-16', '未着手'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        ob_end_clean();

        self::assertSame(0, $exitCode);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('source_processing_start', $log);
        self::assertStringContainsString('source_processing_complete', $log);
        self::assertStringContainsString('"date_filter":{"property":"期限","on_or_after":"2026-04-15","on_or_before":"2026-04-19"}', $log);
        self::assertStringContainsString('"classification_counts":{"overdue":0,"today":1,"upcoming":0,"recent_past":0}', $log);
        self::assertStringContainsString('"duration_ms"', $log);
        self::assertStringContainsString('"report_size_bytes"', $log);
    }

    public function testShowsProjectWithoutRetiredScheduleSummary(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();
        $openai = new StubOpenAIClient('1. 今日の概要' . PHP_EOL . '- 決済システムの確認があります。');
        $config = $this->config();
        $config['sources'][0]['project_property'] = '関連プロジェクト';

        $command = new DailyReportCommand(
            $config,
            new StubNotionClient([
                $this->pageWithProject('Today task', '2026-04-16', '未着手', '決済システム'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack,
            $openai
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        ob_end_clean();

        self::assertSame(0, $exitCode);
        self::assertSame('', $openai->receivedSchedule);
        self::assertStringContainsString('決済システム', (string) $slack->sentText);
    }

    public function testShowsCalendarGenreWithoutRetiredScheduleSummary(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();
        $mail = new StubMailNotifier();
        $openai = new StubOpenAIClient('1. 今日の概要' . PHP_EOL . '- お子様の学校の予定があります。');

        $command = new DailyReportCommand(
            $this->calendarConfig(),
            new StubNotionClient([
                $this->calendarPage('委員会活動', '2026-04-20', '学校'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack,
            $openai,
            $mail
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-17']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringNotContainsString('お子様の学校の予定があります。', $report);
        self::assertStringContainsString('<https://notion.example/%E5%A7%94%E5%93%A1%E4%BC%9A%E6%B4%BB%E5%8B%95|委員会活動>', $report);
        self::assertStringContainsString(
            '<a href="https://notion.example/%E5%A7%94%E5%93%A1%E4%BC%9A%E6%B4%BB%E5%8B%95">委員会活動</a>',
            (string) $mail->sentBody
        );
        self::assertStringContainsString('委員会活動', (string) $mail->sentPlainBody);
        self::assertSame('', $openai->receivedSchedule);
        self::assertStringContainsString('学校', $report);
    }

    public function testFallsBackToLocalReportWhenOpenAISummaryFails(): void
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $logPath = sys_get_temp_dir() . '/notion-daily-report-test-' . uniqid('', true) . '.log';
        $slack = new StubSlackNotifier();

        $command = new DailyReportCommand(
            $this->config(),
            new StubNotionClient([
                $this->page('Today task', '2026-04-16', '未着手'),
            ]),
            new PropertyExtractor($timezone),
            new DateFilter($timezone),
            new ReportBuilder($timezone),
            new Logger($logPath, $timezone),
            $timezone,
            false,
            $slack,
            new FailingOpenAIClient()
        );

        ob_start();
        $exitCode = $command->run(['daily_report.php', '--date=2026-04-16']);
        $output = (string) ob_get_clean();
        $report = (string) $slack->sentText;

        self::assertSame(0, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString('Today task', $report);
        self::assertStringContainsString('今日の予定', $report);
        self::assertStringContainsString('project_trends_summary_complete', (string) file_get_contents($logPath));
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return [
            'sources' => [
                [
                    'enabled' => true,
                    'name' => 'ToDo',
                    'role' => '今日やるべき作業の確認',
                    'data_source_id' => 'source-id',
                    'date_property' => '期限',
                    'status_property' => 'ステータス',
                    'lookback_days' => 1,
                    'lookahead_days' => 3,
                    'exclude_statuses' => ['完了', '中止'],
                    'filter_property_ids' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function multiSourceConfig(): array
    {
        $config = $this->config();
        $config['sources'][0]['data_source_id'] = 'source-1';
        $config['sources'][] = [
            'enabled' => true,
            'name' => '会議予定',
            'role' => '直近の会議準備',
            'data_source_id' => 'source-2',
            'date_property' => '期限',
            'status_property' => null,
            'lookback_days' => 0,
            'lookahead_days' => 7,
            'exclude_statuses' => [],
            'filter_property_ids' => [],
        ];

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function structuredConfig(): array
    {
        return [
            'sources' => [
                [
                    'enabled' => true,
                    'name' => 'ToDo',
                    'role' => '今日やるべき作業の確認',
                    'data_source_id' => 'todo-source',
                    'date_property' => '期限',
                    'status_property' => 'ステータス',
                    'project_property' => '関連プロジェクト',
                    'lookback_days' => 0,
                    'lookahead_days' => 3,
                    'exclude_statuses' => ['完了', '中止'],
                    'filter_property_ids' => [],
                ],
                [
                    'enabled' => true,
                    'name' => '各案件のタスク',
                    'role' => '各案件ごとのタスクの確認',
                    'data_source_id' => 'task-source',
                    'date_property' => 'By when',
                    'status_property' => 'Status',
                    'project_property' => 'Projects',
                    'lookback_days' => 0,
                    'lookahead_days' => 5,
                    'exclude_statuses' => ['Release', 'Archived'],
                    'filter_property_ids' => [],
                ],
                [
                    'enabled' => true,
                    'name' => 'カレンダー',
                    'role' => '今日以降1週間の予定の確認',
                    'data_source_id' => 'calendar-source',
                    'date_property' => 'Date',
                    'status_property' => null,
                    'genre_property' => 'ジャンル',
                    'lookback_days' => 0,
                    'lookahead_days' => 7,
                    'exclude_statuses' => [],
                    'filter_property_ids' => [],
                ],
                [
                    'enabled' => true,
                    'name' => '身分証明書',
                    'role' => '期限切れが迫っている身分証明書の確認',
                    'data_source_id' => 'identity-source',
                    'date_property' => '有効期限',
                    'status_property' => '状態',
                    'genre_property' => '',
                    'lookback_days' => 0,
                    'lookahead_days' => 60,
                    'exclude_statuses' => ['無効'],
                    'filter_property_ids' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function calendarConfig(): array
    {
        return [
            'sources' => [
                [
                    'enabled' => true,
                    'name' => 'カレンダー',
                    'role' => '今日以降1週間の予定の確認',
                    'data_source_id' => 'calendar-source',
                    'date_property' => 'Date',
                    'status_property' => null,
                    'genre_property' => 'ジャンル',
                    'lookback_days' => 0,
                    'lookahead_days' => 7,
                    'exclude_statuses' => [],
                    'filter_property_ids' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function childLunchConfig(): array
    {
        return [
            'sources' => [
                [
                    'enabled' => true,
                    'name' => '子供のお弁当',
                    'role' => '今日の子供のお弁当の献立確認',
                    'data_source_id' => 'child-lunch-source',
                    'date_property' => '日付',
                    'status_property' => '状況',
                    'title_property' => '品名',
                    'lookback_days' => 0,
                    'lookahead_days' => 0,
                    'exclude_statuses' => [],
                    'filter_property_ids' => [],
                    'extra_properties' => [
                        'weekday' => '曜日',
                        'size' => 'サイズ',
                        'shop' => 'お店',
                        'note' => '備考',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function page(string $title, string $date, ?string $status): array
    {
        return [
            'id' => strtolower(str_replace(' ', '-', $title)),
            'url' => 'https://notion.example/' . rawurlencode($title),
            'last_edited_time' => '2026-04-16T00:00:00.000Z',
            'properties' => [
                'Name' => [
                    'type' => 'title',
                    'title' => [
                        ['plain_text' => $title],
                    ],
                ],
                '期限' => [
                    'type' => 'date',
                    'date' => ['start' => $date],
                ],
                'ステータス' => [
                    'type' => 'status',
                    'status' => $status === null ? null : ['name' => $status],
                ],
            ],
        ];
    }

    /**
     * @param array<string, int|float|null> $numbers
     * @return array<string, mixed>
     */
    private function healthPage(string $date, array $numbers): array
    {
        $properties = [
            '日付' => [
                'type' => 'date',
                'date' => ['start' => $date],
            ],
        ];
        foreach ($numbers as $name => $value) {
            $properties[$name] = [
                'type' => 'number',
                'number' => $value,
            ];
        }

        return [
            'id' => 'health-' . md5($date . json_encode($numbers)),
            'created_time' => $date,
            'last_edited_time' => $date,
            'properties' => $properties,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageWithProject(string $title, string $date, ?string $status, string $project): array
    {
        $page = $this->page($title, $date, $status);
        $page['properties']['関連プロジェクト'] = [
            'type' => 'rich_text',
            'rich_text' => [
                ['plain_text' => $project],
            ],
        ];

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function calendarPage(string $title, string $date, string $genre): array
    {
        return [
            'id' => strtolower(str_replace(' ', '-', $title)),
            'url' => 'https://notion.example/' . rawurlencode($title),
            'last_edited_time' => '2026-04-16T00:00:00.000Z',
            'properties' => [
                'Name' => [
                    'type' => 'title',
                    'title' => [
                        ['plain_text' => $title],
                    ],
                ],
                'Date' => [
                    'type' => 'date',
                    'date' => ['start' => $date],
                ],
                'ジャンル' => [
                    'type' => 'select',
                    'select' => ['name' => $genre],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function calendarPageWithEnd(string $title, string $start, string $end, string $genre): array
    {
        $page = $this->calendarPage($title, $start, $genre);
        $page['properties']['Date']['date']['end'] = $end;

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function projectTaskPage(string $title, string $date, ?string $status, string $project): array
    {
        return [
            'id' => strtolower(str_replace(' ', '-', $title)),
            'url' => 'https://notion.example/' . rawurlencode($title),
            'last_edited_time' => '2026-04-16T00:00:00.000Z',
            'properties' => [
                'Name' => [
                    'type' => 'title',
                    'title' => [
                        ['plain_text' => $title],
                    ],
                ],
                'By when' => [
                    'type' => 'date',
                    'date' => ['start' => $date],
                ],
                'Status' => [
                    'type' => 'status',
                    'status' => $status === null ? null : ['name' => $status],
                ],
                'Projects' => [
                    'type' => 'rich_text',
                    'rich_text' => [
                        ['plain_text' => $project],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function projectTaskPageWithRelation(string $title, string $date, ?string $status, string $projectPageId): array
    {
        $page = $this->projectTaskPage($title, $date, $status, '');
        $page['properties']['Projects'] = [
            'type' => 'relation',
            'relation' => [
                ['id' => $projectPageId],
            ],
        ];

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function identityDocumentPage(string $title, string $date, ?string $status): array
    {
        return [
            'id' => strtolower(str_replace(' ', '-', $title)),
            'url' => 'https://notion.example/' . rawurlencode($title),
            'last_edited_time' => '2026-04-16T00:00:00.000Z',
            'properties' => [
                'Name' => [
                    'type' => 'title',
                    'title' => [
                        ['plain_text' => $title],
                    ],
                ],
                '有効期限' => [
                    'type' => 'date',
                    'date' => ['start' => $date],
                ],
                '状態' => [
                    'type' => 'status',
                    'status' => $status === null ? null : ['name' => $status],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function childLunchPage(
        string $name,
        string $date,
        string $weekday,
        string $size,
        string $note,
        ?string $status = null
    ): array
    {
        return [
            'id' => strtolower(rawurlencode($name)),
            'url' => 'https://notion.example/' . rawurlencode($name),
            'last_edited_time' => '2026-05-11T00:00:00.000Z',
            'properties' => [
                '品名' => [
                    'type' => 'title',
                    'title' => [
                        ['plain_text' => $name],
                    ],
                ],
                '日付' => [
                    'type' => 'date',
                    'date' => ['start' => $date],
                ],
                '状況' => [
                    'type' => 'status',
                    'status' => $status === null ? null : ['name' => $status],
                ],
                '曜日' => [
                    'type' => 'rich_text',
                    'rich_text' => [
                        ['plain_text' => $weekday],
                    ],
                ],
                'サイズ' => [
                    'type' => 'select',
                    'select' => ['name' => $size],
                ],
                '備考' => [
                    'type' => 'rich_text',
                    'rich_text' => $note === '' ? [] : [
                        ['plain_text' => $note],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractedItem(string $title, string $date, string $sourceName, string $sourceRole, string $dateStart): array
    {
        return [
            'title' => $title,
            'date' => $date,
            'date_start' => $dateStart,
            'date_has_time' => str_contains($dateStart, 'T'),
            'date_end' => null,
            'date_end_has_time' => false,
            'status' => null,
            'project' => '',
            'genre' => '',
            'source_name' => $sourceName,
            'source_role' => $sourceRole,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function relatedPage(string $title): array
    {
        return [
            'id' => strtolower(str_replace(' ', '-', $title)),
            'properties' => [
                'Name' => [
                    'type' => 'title',
                    'title' => [
                        ['plain_text' => $title],
                    ],
                ],
            ],
        ];
    }
}

final class StubNotionClient implements NotionClientInterface
{
    /**
     * @var array<int, array<string, mixed>>
     */
    public array $createdPages = [];

    /** @var array<int, array<string, mixed>> */
    public array $queries = [];

    /**
     * @param array<int, array<string, mixed>> $pages
     * @param array<string, array<string, mixed>> $relatedPages
     */
    public function __construct(
        private readonly array $pages,
        private readonly array $relatedPages = [],
        private readonly ?RuntimeException $createException = null
    )
    {
    }

    public function queryDataSource(
        string $dataSourceId,
        array $filterPropertyIds = [],
        array $filter = [],
        array $sorts = [],
        ?int $maxResults = null,
        ?\App\MeetingRunBudget $budget = null
    ): array {
        $this->queries[] = [
            'data_source_id' => $dataSourceId,
            'filter_property_ids' => $filterPropertyIds,
            'filter' => $filter,
            'sorts' => $sorts,
            'max_results' => $maxResults,
        ];

        if (array_is_list($this->pages)) {
            return $maxResults === null ? $this->pages : array_slice($this->pages, 0, $maxResults);
        }

        $result = $this->pages[$dataSourceId] ?? [];
        if ($result instanceof RuntimeException) {
            throw $result;
        }

        return $maxResults === null ? $result : array_slice($result, 0, $maxResults);
    }

    public function retrievePage(string $pageId, ?\App\MeetingRunBudget $budget = null): array
    {
        return $this->relatedPages[$pageId] ?? [];
    }

    public function retrievePageMarkdown(string $pageId, \App\MeetingRunBudget $budget): array
    {
        throw new RuntimeException('Project trends must not read the full meeting Markdown.');
    }

    public array $blockChildren = [];

    public function retrieveBlockChildren(string $blockId, ?\App\MeetingRunBudget $budget = null, ?callable $descendInto = null): array
    {
        return $this->blockChildren[$blockId] ?? [];
    }

    public function createPage(string $dataSourceId, array $properties, array $children = [], ?string $markdown = null): array
    {
        if ($this->createException !== null) {
            throw $this->createException;
        }

        $this->createdPages[] = [
            'data_source_id' => $dataSourceId,
            'properties' => $properties,
            'children' => $children,
            'markdown' => $markdown,
        ];

        return [
            'id' => 'created-report',
            'url' => 'https://notion.example/created-report',
        ];
    }
}

final class StubSlackNotifier implements SlackNotifierInterface
{
    public ?string $sentText = null;

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(string $text): void
    {
        $this->sentText = $text;
    }
}

final class StubOpenAIClient implements OpenAIClientInterface
{
    public string $receivedSchedule = '';
    public string $receivedProjectTrends = '';
    public int $trendCalls = 0;

    public function __construct(private readonly string $summary, private readonly array $trends = [])
    {
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function summarize(string $schedule): string
    {
        $this->receivedSchedule = $schedule;
        return json_encode(['highlights' => array_slice(explode(PHP_EOL, $this->summary), 0, 2), 'meeting_points' => []], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function summarizeProjectTrends(string $meetings): string
    {
        $this->receivedProjectTrends = $meetings;
        $this->trendCalls++;
        return json_encode(['project_trends' => $this->trends], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

final class FailingOpenAIClient implements OpenAIClientInterface
{
    public function isConfigured(): bool
    {
        return true;
    }

    public function summarize(string $schedule): string
    {
        throw new OpenAIException('OpenAI model is not available.');
    }

    public function summarizeProjectTrends(string $meetings): string
    {
        throw new OpenAIException('OpenAI model is not available.');
    }
}

final class StubMailNotifier implements MailNotifierInterface
{
    public ?string $sentSubject = null;
    public ?string $sentBody = null;
    public ?string $sentPlainBody = null;
    public bool $sentBodyIsHtml = false;
    /** @var array<int, array{subject: string, body: string, plain_body: ?string, body_is_html: bool}> */
    public array $sentMessages = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(string $subject, string $body, ?string $plainBody = null, bool $bodyIsHtml = false): void
    {
        $this->sentSubject = $subject;
        $this->sentBody = $body;
        $this->sentPlainBody = $plainBody;
        $this->sentBodyIsHtml = $bodyIsHtml;
        $this->sentMessages[] = [
            'subject' => $subject,
            'body' => $body,
            'plain_body' => $plainBody,
            'body_is_html' => $bodyIsHtml,
        ];
    }
}

final class FailingMailNotifier implements MailNotifierInterface
{
    public function isConfigured(): bool
    {
        return true;
    }

    public function send(string $subject, string $body, ?string $plainBody = null, bool $bodyIsHtml = false): void
    {
        throw new RuntimeException('SMTP is unavailable.');
    }
}
