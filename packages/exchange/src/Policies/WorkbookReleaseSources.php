<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Closure;
use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Contracts\ResolvedEmbeddedSource;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReleaseRevisionProtection;

/** Resolve pinned semantic links from the configured Sheets extension without loading external URLs. */
#[Api(since: '1.0')]
final readonly class WorkbookReleaseSources implements EmbeddedSourceResolver
{
    private string $prefix;

    /**
     * Pass WorkbookReviewSource::freeze(...) from the optional Sheets module.
     *
     * @param  Closure(DriveContext, string, string, string, string, list<string>, list<string>): array<string, mixed>  $freeze
     */
    public function __construct(private Closure $freeze, string $origin, string $pathPrefix = '/office/workbooks')
    {
        if (preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?/?$~D', $origin) !== 1
            || preg_match('~^(/[a-zA-Z0-9_-]+)+/?$~D', $pathPrefix) !== 1) {
            throw new InvalidArgumentException('Use the HTTPS origin and path prefix configured for workbook links.');
        }
        $this->prefix = rtrim($origin, '/').rtrim($pathPrefix, '/').'/';
    }

    /** @param array<string, mixed> $document
     * @return list<ResolvedEmbeddedSource>
     */
    public function resolveForDocument(DriveContext $context, array $document, int|string $nodeId): array
    {
        $sources = [];
        foreach ($this->links($document) as $href) {
            if (isset($sources[$href])) {
                continue;
            }
            if (count($sources) >= 64) {
                throw ExchangeException::invalidCommand('A release accepts up to 64 sources.', 'source_limit');
            }
            $sources[$href] = $this->resolve($context, $href);
        }

        return array_values($sources);
    }

    /** @param array<mixed> $node
     * @return iterable<string>
     */
    private function links(array $node): iterable
    {
        foreach (is_array($node['marks'] ?? null) ? $node['marks'] : [] as $mark) {
            if (is_array($mark) && ($mark['type'] ?? null) === 'link' && is_array($mark['attrs'] ?? null)) {
                $href = $mark['attrs']['href'] ?? null;
                if (is_string($href) && str_starts_with(trim($href), $this->prefix)) {
                    yield trim($href);
                }
            }
        }
        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (is_array($child)) {
                yield from $this->links($child);
            }
        }
    }

    private function resolve(DriveContext $context, string $href): ResolvedEmbeddedSource
    {
        $suffix = substr($href, strlen($this->prefix));
        if (preg_match('~^([A-Za-z0-9_-]{1,255})/tables/([A-Za-z0-9_-]{1,255})\?([^#]+)$~D', $suffix, $path) !== 1) {
            throw ExchangeException::sourceUnavailable('pinned_semantic_link_required');
        }
        [, $node, $table, $query] = $path;
        $params = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (! in_array($name, ['rows', 'cols', 'sheet', 'rev'], true) || isset($params[$name])) {
                throw ExchangeException::sourceUnavailable('invalid_workbook_selector');
            }
            $params[$name] = urldecode($value);
        }
        $revision = $params['rev'] ?? '';
        $sheet = $params['sheet'] ?? '';
        $rows = explode(',', $params['rows'] ?? '');
        $columns = explode(',', $params['cols'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $revision) !== 1 || preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $sheet) !== 1
            || array_any([...$rows, ...$columns], static fn (string $id): bool => preg_match('/^[^\x00-\x1f,]{1,255}$/uD', $id) !== 1)) {
            throw ExchangeException::sourceUnavailable('pinned_semantic_link_required');
        }
        try {
            $source = ($this->freeze)($context, $node, $revision, $sheet, $table, $rows, $columns);
        } catch (RuntimeException $error) {
            if (! is_a($error, 'Vaulter\\Sheets\\Data\\WorkbookProblem')) {
                throw $error;
            }
            $status = get_object_vars($error)['status'] ?? null;
            if (in_array($status, [403, 404], true)) {
                throw ExchangeException::sourceAccessDenied(reason: 'embedded_source_access_denied');
            }

            throw ExchangeException::sourceUnavailable('workbook_snapshot_unavailable', $error);
        }
        $selector = ['sheet_id' => $sheet, 'table_id' => $table, 'row_ids' => $rows, 'column_ids' => $columns];
        $value = $source['resolvedValue'] ?? null;
        $digest = $source['valueSha256'] ?? null;
        if (($source['sourceKind'] ?? null) !== ExchangeReleaseRevisionProtection::WORKBOOK
            || ($source['sourceNodeId'] ?? null) !== $node || ($source['sourceRevisionId'] ?? null) !== $revision
            || ($source['sourceSelector'] ?? null) !== $selector || ! is_array($value)
            || ! is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw ExchangeException::sourceUnavailable('workbook_snapshot_mismatch');
        }

        /** @var array<string, mixed> $value */
        return new ResolvedEmbeddedSource(
            $href, ExchangeReleaseRevisionProtection::WORKBOOK, $node, $revision,
            $selector, self::display($value, $rows, $columns), $value, $digest,
        );
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $rows
     * @param  list<string>  $columns
     */
    private static function display(array $value, array $rows, array $columns): string
    {
        $cells = $value['cells'] ?? null;
        if (($value['calculation_state'] ?? null) !== 'calculated' || ! is_int($value['calculated_position'] ?? null)
            || ! is_array($cells) || ! array_is_list($cells) || count($cells) !== count($rows) * count($columns)) {
            throw ExchangeException::sourceUnavailable('workbook_calculation_incomplete');
        }
        $lines = [];
        $index = 0;
        foreach ($rows as $rowId) {
            $line = [];
            foreach ($columns as $columnId) {
                $cell = $cells[$index++];
                if (! is_array($cell) || ($cell['row_id'] ?? null) !== $rowId || ($cell['column_id'] ?? null) !== $columnId
                    || ! is_string($cell['display_text'] ?? null) || ($cell['calc_error'] ?? null) !== null) {
                    throw ExchangeException::sourceUnavailable('workbook_cell_unavailable');
                }
                $line[] = $cell['display_text'];
            }
            $lines[] = implode(' | ', $line);
        }
        $display = implode(' / ', $lines);
        if (strlen($display) > 1000 || trim($display) === '') {
            throw ExchangeException::sourceUnavailable('workbook_display_out_of_bounds');
        }

        return $display;
    }
}
