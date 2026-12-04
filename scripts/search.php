<?php
/**
 * search.php — поиск эмитента по названию (api/search/companies внутри окна браузера).
 *
 *   php search.php --query "Группа ЛСР" [--page 1] [--size 20]
 *
 * stdout: {ok, query, total, page, companies: [{id, name, district, region, branch, last_activity, doc_count}]}
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$q = trim((string)EDClient::opt($args, 'query', EDClient::opt($args, 'q', '')));
if ($q === '') {
    EDClient::fail('нужен --query "название эмитента или его часть"', ['example' => 'php search.php --query "Группа ЛСР"']);
}
$page = max(1, (int)EDClient::opt($args, 'page', 1));
$size = min(100, max(1, (int)EDClient::opt($args, 'size', 20)));
try {
    $j = EDClient::api('/api/search/companies', [
        'textfield' => $q, 'radReg' => 'FederalDistricts', 'districtsCheckboxGroup' => '-1', 'regionsCheckboxGroup' => '-1',
        'branchesCheckboxGroup' => '-1', 'lastPageSize' => (string)$size, 'lastPageNumber' => (string)$page, 'query' => $q,
    ]);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$companies = [];
foreach ($j['foundCompaniesList'] ?? [] as $c) {
    $companies[] = [
        'id' => (int)($c['id'] ?? 0),
        'name' => EDClient::text((string)($c['name'] ?? '')),
        'district' => $c['district'] ?? null,
        'region' => $c['region'] ?? null,
        'branch' => $c['branch'] ?? null,
        'last_activity' => EDClient::isoDateTime((string)($c['lastActivity'] ?? '')),
        'doc_count' => (int)($c['docCount'] ?? 0),
        'url' => EDClient::BASE . '/portal/company.aspx?id=' . (int)($c['id'] ?? 0),
    ];
}
EDClient::out([
    'query' => $q,
    'page' => $page,
    'size' => $size,
    'total' => (int)($j['allFoundCompanies'] ?? $j['pagingInfo']['totalItems'] ?? count($companies)),
    'pages' => (int)($j['pagingInfo']['totalPages'] ?? 1),
    'companies' => $companies,
]);
