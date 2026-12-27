<?php

namespace App\Services;

use Google\Analytics\Data\V1beta\Client\BetaAnalyticsDataClient;
use Google\Analytics\Data\V1beta\DateRange;
use Google\Analytics\Data\V1beta\Dimension;
use Google\Analytics\Data\V1beta\Filter;
use Google\Analytics\Data\V1beta\Filter\InListFilter;
use Google\Analytics\Data\V1beta\FilterExpression;
use Google\Analytics\Data\V1beta\Metric;
use Google\Analytics\Data\V1beta\OrderBy;
use Google\Analytics\Data\V1beta\OrderBy\MetricOrderBy;
use Google\Analytics\Data\V1beta\RunReportRequest;
use Illuminate\Support\Facades\Cache;

/**
 * إحصائيات الزوار بلوحة تحكم الأدمن، مجلوبة من GA4 Data API (قراءة فقط عبر service account).
 * نتائج كل مدى زمني تُخزَّن مؤقتاً ساعة كاملة لتفادي استهلاك حصة الاستعلامات اليومية لـGA4.
 */
class GoogleAnalyticsService
{
    private const CACHE_MINUTES = 60;

    /** ترتيب القمع كما تُرسَل الأحداث فعلياً عبر GTM (src/lib/gtm.js بالفرونت) */
    private const FUNNEL_EVENTS = ['view_item', 'sign_up', 'begin_checkout', 'purchase'];

    public function overview(int $days = 30): array
    {
        return Cache::remember(
            "google_analytics.overview.{$days}",
            now()->addMinutes(self::CACHE_MINUTES),
            fn () => $this->fetchOverview($days)
        );
    }

    private function fetchOverview(int $days): array
    {
        $client = $this->client();
        $property = 'properties/'.config('services.google_analytics.property_id');

        $daily = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'date']),
        ], [
            new Metric(['name' => 'activeUsers']),
            new Metric(['name' => 'screenPageViews']),
        ]);

        $sources = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'sessionDefaultChannelGroup']),
        ], [
            new Metric(['name' => 'sessions']),
        ], [$this->orderByMetricDesc('sessions')]);

        $pages = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'pagePath']),
        ], [
            new Metric(['name' => 'screenPageViews']),
        ], [$this->orderByMetricDesc('screenPageViews')], 10);

        $devices = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'deviceCategory']),
        ], [
            new Metric(['name' => 'activeUsers']),
        ], [$this->orderByMetricDesc('activeUsers')]);

        $userRoles = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'customUser:user_role']),
        ], [
            new Metric(['name' => 'activeUsers']),
        ], [$this->orderByMetricDesc('activeUsers')]);

        $newVsReturning = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'newVsReturning']),
        ], [
            new Metric(['name' => 'activeUsers']),
        ], [$this->orderByMetricDesc('activeUsers')]);

        $countries = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'country']),
        ], [
            new Metric(['name' => 'activeUsers']),
        ], [$this->orderByMetricDesc('activeUsers')], 10);

        $funnelFilter = new FilterExpression([
            'filter' => new Filter([
                'field_name' => 'eventName',
                'in_list_filter' => new InListFilter(['values' => self::FUNNEL_EVENTS]),
            ]),
        ]);

        $funnelRows = $this->runReport($client, $property, $days, [
            new Dimension(['name' => 'eventName']),
        ], [
            new Metric(['name' => 'eventCount']),
        ], dimensionFilter: $funnelFilter);

        $funnelCounts = collect($funnelRows)->mapWithKeys(
            fn (array $row) => [$row['dimensions'][0] => (int) $row['metrics'][0]]
        );

        return [
            'summary' => $this->summarize($daily),
            'trend' => array_map(fn (array $row) => [
                'date' => $this->formatDate($row['dimensions'][0]),
                'visitors' => (int) $row['metrics'][0],
                'pageViews' => (int) $row['metrics'][1],
            ], $daily),
            'trafficSources' => array_map(fn (array $row) => [
                'source' => $row['dimensions'][0],
                'sessions' => (int) $row['metrics'][0],
            ], $sources),
            'topPages' => array_map(fn (array $row) => [
                'path' => $row['dimensions'][0],
                'views' => (int) $row['metrics'][0],
            ], $pages),
            'devices' => array_map(fn (array $row) => [
                'device' => $row['dimensions'][0],
                'visitors' => (int) $row['metrics'][0],
            ], $devices),
            'funnel' => array_map(fn (string $event) => [
                'event' => $event,
                'count' => $funnelCounts->get($event, 0),
            ], self::FUNNEL_EVENTS),
            'userRoles' => array_map(fn (array $row) => [
                'role' => $row['dimensions'][0] ?: 'unknown',
                'visitors' => (int) $row['metrics'][0],
            ], $userRoles),
            'newVsReturning' => array_map(fn (array $row) => [
                'type' => $row['dimensions'][0] ?: 'unknown',
                'visitors' => (int) $row['metrics'][0],
            ], $newVsReturning),
            'countries' => array_map(fn (array $row) => [
                'country' => $row['dimensions'][0] ?: 'unknown',
                'visitors' => (int) $row['metrics'][0],
            ], $countries),
        ];
    }

    /** مجموع الزوار لليوم الأخير، آخر 7 أيام، وكامل المدى المطلوب — من نفس تقرير الـtrend اليومي. */
    private function summarize(array $daily): array
    {
        $sorted = collect($daily)->sortBy(fn (array $row) => $row['dimensions'][0])->values();

        return [
            'today' => (int) ($sorted->last()['metrics'][0] ?? 0),
            'last7Days' => (int) $sorted->slice(-7)->sum(fn (array $row) => (int) $row['metrics'][0]),
            'totalPeriod' => (int) $sorted->sum(fn (array $row) => (int) $row['metrics'][0]),
        ];
    }

    private function orderByMetricDesc(string $metricName): OrderBy
    {
        return new OrderBy([
            'metric' => new MetricOrderBy(['metric_name' => $metricName]),
            'desc' => true,
        ]);
    }

    /** @param Dimension[] $dimensions @param Metric[] $metrics @param OrderBy[] $orderBys */
    private function runReport(
        BetaAnalyticsDataClient $client,
        string $property,
        int $days,
        array $dimensions,
        array $metrics,
        array $orderBys = [],
        ?int $limit = null,
        ?FilterExpression $dimensionFilter = null
    ): array {
        $request = (new RunReportRequest())
            ->setProperty($property)
            ->setDateRanges([
                new DateRange(['start_date' => "{$days}daysAgo", 'end_date' => 'today']),
            ])
            ->setDimensions($dimensions)
            ->setMetrics($metrics);

        if ($orderBys) {
            $request->setOrderBys($orderBys);
        }

        if ($limit) {
            $request->setLimit($limit);
        }

        if ($dimensionFilter) {
            $request->setDimensionFilter($dimensionFilter);
        }

        $rows = [];

        foreach ($client->runReport($request)->getRows() as $row) {
            $rows[] = [
                'dimensions' => array_map(fn ($value) => $value->getValue(), iterator_to_array($row->getDimensionValues())),
                'metrics' => array_map(fn ($value) => $value->getValue(), iterator_to_array($row->getMetricValues())),
            ];
        }

        return $rows;
    }

    private function formatDate(string $yyyymmdd): string
    {
        return substr($yyyymmdd, 0, 4).'-'.substr($yyyymmdd, 4, 2).'-'.substr($yyyymmdd, 6, 2);
    }

    private function client(): BetaAnalyticsDataClient
    {
        putenv('GOOGLE_APPLICATION_CREDENTIALS='.config('services.google_analytics.credentials_path'));

        return new BetaAnalyticsDataClient();
    }
}
