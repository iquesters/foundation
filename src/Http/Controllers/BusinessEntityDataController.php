<?php

namespace Iquesters\Foundation\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;
use Iquesters\Foundation\Constants\EntityListParams;
use Iquesters\Foundation\Constants\HttpStatusCode;
use Iquesters\Foundation\Http\Query\ParsesListQuery;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityRecords;
use Iquesters\Foundation\Services\Entity\EntityErrorMapper;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRulesRegistry;
use Iquesters\Foundation\Services\Records\RecordSaver;
use Iquesters\Foundation\System\Http\ApiResponse;
use Throwable;

/**
 * CRUD API over business entity records (one record across several entity
 * tables), at /api/foundation/v1/business-entity/{action}/{slug}[/{uid}].
 * The {uid} is the root record's uid. See BusinessEntityRecords.
 */
class BusinessEntityDataController extends Controller
{
    use ParsesListQuery;

    /** Request keys that are never field values. */
    private const RESERVED_PAYLOAD_KEYS = ['_token', '_method'];

    public function __construct(
        private readonly BusinessEntityRecords $records,
        private readonly EntityErrorMapper $errors,
        private readonly RecordSaver $saver,
        private readonly RecordRulesRegistry $rules,
    ) {}

    public function list(Request $request, string $slug)
    {
        try {
            [, $definition] = $this->records->resolve($slug);
            $this->records->authorize($definition, 'view');

            $offset = max((int) $request->query('offset', 0), 0);
            $length = min(max((int) $request->query('length', 50), 1), EntityListParams::MAX_LENGTH);
            $search = $request->query(EntityListParams::PARAM_SEARCH);

            [$total, $records] = $this->records->paginate(
                $definition,
                $this->parseListFilters($request->query()),
                $this->parseListSorts((string) $request->query('sort', '')),
                $offset,
                $length,
                is_string($search) ? $search : null
            );

            return ApiResponse::paginated($records, $total, $length, (int) floor($offset / $length) + 1, 'Request successful');
        } catch (Throwable $e) {
            return $this->errorResponse($e, $slug);
        }
    }

    public function show(string $slug, string $uid)
    {
        try {
            [, $definition] = $this->records->resolve($slug);
            $this->records->authorize($definition, 'view');

            $record = $this->records->find($definition, $uid);

            if (! $record) {
                return ApiResponse::error('Record not found', HttpStatusCode::HTTP_NOT_FOUND, ['business_entity' => $slug, 'data_uid' => $uid]);
            }

            return ApiResponse::success($record, 'Request successful');
        } catch (Throwable $e) {
            return $this->errorResponse($e, $slug, $uid);
        }
    }

    public function store(Request $request, string $slug)
    {
        try {
            $answer = RecordAnswer::of($this->save($slug, 'create', null, $this->input($request)), 'Record created successfully');

            return ApiResponse::created($answer->data, $answer->message);
        } catch (Throwable $e) {
            return $this->errorResponse($e, $slug);
        }
    }

    public function update(Request $request, string $slug, string $uid)
    {
        try {
            $answer = RecordAnswer::of($this->save($slug, 'update', $uid, $this->input($request)), 'Record updated successfully');

            return ApiResponse::success($answer->data, $answer->message);
        } catch (Throwable $e) {
            return $this->errorResponse($e, $slug, $uid);
        }
    }

    public function delete(string $slug, string $uid)
    {
        try {
            $answer = RecordAnswer::of($this->save($slug, 'delete', $uid, []), 'Record deleted successfully');

            return ApiResponse::success($answer->data, $answer->message);
        } catch (Throwable $e) {
            return $this->errorResponse($e, $slug, $uid);
        }
    }

    /**
     * Choices for a reference part ({value, label} list), used by the form's
     * select / checkbox fields ("optionsFrom": {"url": ...}). Needs
     * entity.{table}.view on the referenced table.
     */
    public function options(Request $request, string $slug, string $alias)
    {
        try {
            [, $definition] = $this->records->resolve($slug);
            $search = $request->query('search');

            return ApiResponse::success(
                $this->records->options($definition, $alias, is_string($search) ? $search : null, (int) $request->query('limit', 100)),
                'Request successful'
            );
        } catch (Throwable $e) {
            return $this->errorResponse($e, $slug);
        }
    }

    /**
     * Save by the module's own rules for this business entity (RecordRules), else as someone who
     * may write all its tables.
     *
     * @return mixed the answer's data, or a RecordAnswer of the rules
     */
    private function save(string $slug, string $action, ?string $uid, array $input): mixed
    {
        [, $definition] = $this->records->resolve($slug);
        $rules = $this->rules->ofBusinessEntity($slug);
        if (! $rules) {
            $this->records->authorize($definition, $action);
        }

        $record = $this->saver->run($rules, $action, $uid, $input, function (array $input, RecordHistory $history) use ($definition, $rules, $action, $uid) {
            $payload = Arr::except($input, 'meta');
            $meta = (array) ($input['meta'] ?? []);

            return match ($action) {
                'create' => $this->records->create($definition, $payload, $meta, $history, trusted: $rules !== null),
                'update' => $this->records->update($definition, $uid, $payload, $meta, $history, trusted: $rules !== null),
                'delete' => $this->records->delete($definition, $uid, $history),
            };
        });

        return $rules ? $rules->saved($action, $record) : $record;
    }

    private function input(Request $request): array
    {
        return $request->except(self::RESERVED_PAYLOAD_KEYS);
    }

    private function errorResponse(Throwable $e, string $slug, ?string $uid = null)
    {
        [$status, $message, $errors] = $this->errors->map($e, "business-entity/{$slug}", $uid);

        return ApiResponse::error($message, $status, $errors);
    }
}
