<?php

declare(strict_types=1);

namespace Kpapy\Concerns;

use Closure;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;
use Kpapy\Http\ApiException;
use Kpapy\Secret;
use Kpapy\Storage\UploadHandler;
use Kpapy\Storage\UploadReader;
use Kpapy\Storage\UploadValidator;
use RuntimeException;
use Throwable;

/**
 * Escriptura: alta, edició, esborrat, restauració, operacions pròpies, accions massives i fitxers.
 *
 * @mixin \Kpapy\Resource
 */
trait Writes
{
    // ------------------------------------------------------------------
    // Operacions
    // ------------------------------------------------------------------

    protected function createOperation(): ResponseInterface
    {
        if (! $this->can('add')) {
            throw ApiException::forbidden();
        }

        $input = $this->readInput('add');
        [$data, $nn, $tr, $files] = $this->prepareData($input, 'add', null, null);

        $id  = $this->save('add', null, null, $data, $nn, $tr, $files);
        $row = $this->findRecord($id, 'with') ?? throw ApiException::notFound();

        return $this->itemResponse($row, 201, ['Location' => $this->url($id)]);
    }

    protected function updateOperation(string $id, bool $full): ResponseInterface
    {
        $old = $this->findRecord($id);

        if ($old === null) {
            throw ApiException::notFound();
        }

        if (! $this->can('edit', $old)) {
            throw ApiException::forbidden();
        }

        $this->checkIfMatch($old);

        $input = $this->readInput('edit');
        [$data, $nn, $tr, $files] = $this->prepareData($input, 'edit', $id, $old, $full);

        $this->save('edit', $id, $old, $data, $nn, $tr, $files);

        return $this->itemResponse($this->findRecord($id, 'with') ?? throw ApiException::notFound(), 200);
    }

    protected function deleteOperation(string $id): ResponseInterface
    {
        $purge = in_array($this->request->getGet('purge'), ['1', 'true'], true);
        $row   = $this->findRecord($id, $purge ? 'with' : 'none');

        if ($row === null) {
            throw ApiException::notFound();
        }

        $permission = $purge && $this->softDeletes ? 'purge' : 'delete';

        if (! $this->can($permission, $row)) {
            throw ApiException::forbidden();
        }

        $this->checkIfMatch($row);
        $this->deleteRecord($id, $row, $purge || ! $this->softDeletes);

        return $this->responder->noContent();
    }

    protected function restoreOperation(string $id): ResponseInterface
    {
        $row = $this->findRecord($id, 'only');

        if ($row === null) {
            throw ApiException::notFound();
        }

        if (! $this->can('restore', $row)) {
            throw ApiException::forbidden();
        }

        $this->restoreRecord($id, $row);

        return $this->itemResponse($this->findRecord($id) ?? throw ApiException::notFound(), 200);
    }

    protected function customOperation(string $key, ?string $id, string $method): ResponseInterface
    {
        $operation = $this->operations[$key];

        if ($method !== $operation['method']) {
            throw ApiException::methodNotAllowed([$operation['method']]);
        }

        $row = null;

        if ($operation['row']) {
            $row = $this->findRecord((string) $id, $operation['trash'] ? 'only' : 'none') ?? throw ApiException::notFound();
        }

        if (($operation['trash'] && ! $this->can('trash', $row))
            || ! $this->can($operation['permission'], $row)
            || ($operation['visible'] instanceof Closure && ! ($operation['visible'])($row))) {
            throw ApiException::forbidden();
        }

        $result = ($operation['callback'])($id, $row, $this);

        return $this->operationResponse($result, $operation['status']);
    }

    protected function operationResponse(mixed $result, int $status = 200): ResponseInterface
    {
        return match (true) {
            $result instanceof ResponseInterface => $result,
            $result === null, $result === true   => $this->responder->noContent(),
            $result === false                    => throw new ApiException(409, 'operation-failed'),
            is_string($result)                   => $this->responder->item(['message' => $result], [], [], $status),
            default                              => $this->responder->item((array) $result, [], [], $status),
        };
    }

    protected function bulkOperation(): ResponseInterface
    {
        if (! $this->can('bulk')) {
            throw ApiException::forbidden();
        }

        $body   = $this->jsonBody();
        $action = $body['action'] ?? null;
        $codes  = $body['ids'] ?? null;

        if (! is_string($action) || ! is_array($codes) || $codes === [] || count($codes) > 1000) {
            throw ApiException::validation(['ids' => [lang('Kpapy.bulkInvalid')]]);
        }

        $builtin    = ['delete' => 'delete', 'restore' => 'restore', 'purge' => 'purge'];
        $custom     = $this->bulkActions[$action] ?? null;
        $permission = $custom !== null ? ($custom['permission'] ?? null) : ($builtin[$action] ?? throw ApiException::validation(['action' => [lang('Kpapy.bulkUnknown', [$action])]]));
        $trash      = in_array($action, ['restore', 'purge'], true) ? 'with' : 'none';

        // Una acció sense permís propi pot fer qualsevol cosa: amb "recurs.list" no n'hi ha prou
        if ($custom !== null && $permission === null && ! $this->scopeAllows($action)) {
            throw ApiException::forbidden();
        }

        [$rows, $skipped] = $this->bulkRows($codes, $permission, $trash);

        $processed = [];
        $message   = null;

        if ($custom !== null && $rows !== []) {
            $message   = ($custom['callback'])(array_map('strval', array_keys($rows)), $this);
            $processed = array_map(fn ($id): string => $this->encodeId((string) $id), array_keys($rows));
        } elseif ($custom === null) {
            foreach ($rows as $id => $row) {
                $id = (string) $id;

                // Cada registre és independent: el que no es pot fer es diu, i els altres es fan
                try {
                    match ($action) {
                        'delete'  => $this->deleteRecord($id, $row, ! $this->softDeletes),
                        'purge'   => $this->deleteRecord($id, $row, true),
                        'restore' => $this->restoreRecord($id, $row),
                    };

                    $processed[] = $this->encodeId($id);
                } catch (ApiException $e) {
                    $skipped[] = array_filter(['id' => $this->encodeId($id), 'reason' => $e->type, 'detail' => $e->getMessage()], static fn (string $v): bool => $v !== '');
                }
            }
        }

        return $this->responder->item(array_filter([
            'processed' => $processed,
            'skipped'   => $skipped,
            'message'   => is_string($message) ? $message : null,
        ], static fn ($v): bool => $v !== null));
    }

    /**
     * Registres d'una acció massiva que existeixen i on es té permís, i els que se salten.
     *
     * @param array<array-key, mixed> $codes
     *
     * @return array{0: array<array-key, array<string, mixed>>, 1: list<array<string, string>>}
     */
    protected function bulkRows(array $codes, ?string $permission, string $trash): array
    {
        $ids     = [];
        $skipped = [];
        $rows    = [];

        foreach ($codes as $code) {
            $code       = is_scalar($code) ? (string) $code : '';
            $ids[$code] = $this->decodeId($code);
        }

        $found = $this->findRecords(array_values(array_filter($ids, static fn (?string $id): bool => $id !== null)), $trash);

        foreach ($ids as $code => $id) {
            $row = $id === null ? null : ($found[$id] ?? null);

            if ($row === null || ($permission !== null && ! $this->can($permission, $row))) {
                $skipped[] = ['id' => (string) $code, 'reason' => $row === null ? 'not-found' : 'forbidden'];

                continue;
            }

            $rows[$id] = $row;
        }

        return [$rows, $skipped];
    }

    // ------------------------------------------------------------------
    // Entrada
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    protected function jsonBody(): array
    {
        $raw = (string) $this->request->getBody();

        if (strlen($raw) > $this->config->maxBodySize * 1024) {
            throw new ApiException(413, 'payload-too-large');
        }

        if (trim($raw) === '') {
            return [];
        }

        $type = strtolower($this->request->getHeaderLine('Content-Type'));

        if (! str_contains($type, 'json')) {
            throw ApiException::unsupportedMediaType();
        }

        try {
            $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw ApiException::badRequest(lang('Kpapy.invalidJson'));
        }

        if (! is_array($body) || array_is_list($body) && $body !== []) {
            throw ApiException::badRequest(lang('Kpapy.invalidJson'));
        }

        return $body;
    }

    /**
     * Cos de la petició (JSON o multipart) filtrat als camps que es poden escriure.
     *
     * @return array<string, mixed>
     */
    protected function readInput(string $mode): array
    {
        $type = strtolower($this->request->getHeaderLine('Content-Type'));
        $body = str_contains($type, 'multipart/form-data') || str_contains($type, 'application/x-www-form-urlencoded')
            ? (array) $this->request->getPost()
            : $this->jsonBody();

        $allowed = $this->inputFields($mode);
        $input   = [];
        $extra   = [];

        foreach ($body as $key => $value) {
            $key = (string) $key;

            if (in_array($key, $allowed, true)) {
                $input[$key] = $value;
            } elseif ($key !== $this->primaryKey) {
                $extra[] = $key;
            }
        }

        if ($extra !== [] && $this->config->strictInput) {
            throw ApiException::validation(array_fill_keys($extra, [lang('Kpapy.fieldNotWritable')]));
        }

        return $input;
    }

    /**
     * Converteix i valida l'entrada.
     *
     * @param array<string, mixed>      $input
     * @param array<string, mixed>|null $old
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>, 2: array<string, array<string, mixed>>, 3: array<string, UploadedFile>}
     */
    protected function prepareData(array $input, string $mode, ?string $id, ?array $old, bool $full = false): array
    {
        $data   = [];
        $nn     = [];
        $tr     = [];
        $files  = [];
        $errors = [];
        $scope  = $this->scopeValues();
        $fields = $this->inputFields($mode);

        // Alta (i PUT): els valors per defecte dels camps que no s'envien
        if ($mode === 'add') {
            foreach ($this->defaults as $field => $value) {
                if (! array_key_exists($field, $input) && in_array($field, $fields, true)) {
                    $input[$field] = $value instanceof Closure ? $value() : $value;
                }
            }
        }

        foreach ($fields as $field) {
            if (array_key_exists($field, $scope)) {
                continue;
            }

            $type = $this->typeOf($field);

            if (in_array($type, ['upload', 'image'], true)) {
                $file = $this->request->getFile($field);

                if ($file instanceof UploadedFile && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                    $files[$field] = $file;
                }

                continue;
            }

            if (! array_key_exists($field, $input)) {
                continue;
            }

            try {
                $value = $input[$field];

                if ($type === 'relation_nn') {
                    $nn[$field] = $this->convertNN($field, $value);
                } elseif ($type === 'translation') {
                    $tr[$field] = $this->convertTranslation($field, $value);
                } else {
                    $converted = $this->convertInput($field, $value, $mode);

                    if ($converted !== ['skip']) {
                        $data[$field] = $converted[0];
                    }
                }
            } catch (ApiException $e) {
                $errors[$field] = [$e->getMessage()];
            }
        }

        foreach ($scope as $field => $value) {
            $data[$field] = $value;
        }

        // Validació: tots els camps a l'alta i amb PUT; només els enviats amb PATCH
        $validate = array_diff($mode === 'add' || $full ? $fields : array_keys([...$data, ...$nn]), array_keys($scope));
        $errors += $this->validateData($validate, $data, $nn, $mode, $id);
        $errors += $this->validateTranslations($tr, $mode, $id);

        foreach ($files as $field => $file) {
            if (($message = $this->checkUpload($field, $file, $id, [...(array) $old, ...$data])) !== null) {
                $errors[$field] = [$message];
            }
        }

        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        return [$data, $nn, $tr, $files];
    }

    /**
     * @param array<array-key, string>    $fields
     * @param array<string, mixed>        $data
     * @param array<string, list<string>> $nn
     *
     * @return array<string, list<string>> camp => missatges
     */
    private function validateData(array $fields, array $data, array $nn, string $mode, ?string $id): array
    {
        $rules = [];

        foreach ($fields as $field) {
            if ($this->isTranslated($field) || in_array($this->typeOf($field), ['upload', 'image'], true)) {
                continue;
            }

            $fieldRules = $this->fieldRules($field, $mode, $id);

            if ($fieldRules !== []) {
                $rules[$field] = ['label' => $field, 'rules' => $fieldRules, 'errors' => $this->ruleMessages[$field] ?? []];
            }
        }

        if ($rules === []) {
            return [];
        }

        $validation = service('validation', null, false);
        $values     = $data;

        foreach ($nn as $field => $ids) {
            $values[$field] = $ids === [] ? '' : $ids;
        }

        if ($id !== null) {
            $values[$this->primaryKey] = $id;
        }

        return $validation->setRules($rules)->run($values) ? [] : array_map(static fn (string $message): array => [$message], $validation->getErrors());
    }

    /**
     * Valor que es desa d'un camp. ['skip'] = no es desa (p. ex. contrasenya buida en editar).
     *
     * @return array{0: mixed}|array{0: 'skip'}
     */
    protected function convertInput(string $field, mixed $value, string $mode): array
    {
        if (isset($this->relations[$field])) {
            return [$this->convertRelation($field, $value)];
        }

        if ($value === null) {
            return [null];
        }

        $type = $this->typeOf($field);

        return match ($type) {
            'bool'             => [$this->convertBool($value)],
            'int'              => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value)) ? [(int) $value] : throw self::invalid('invalidNumber'),
            'float', 'decimal' => is_numeric($value) ? [(string) $value] : throw self::invalid('invalidNumber'),
            'date', 'datetime' => [$this->convertDate($value, $type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s')],
            'json'             => [json_encode($value, JSON_UNESCAPED_UNICODE)],
            'enum'             => is_scalar($value) && array_key_exists((string) $value, (array) ($this->typeOptions($field)['options'] ?? [])) ? [(string) $value] : throw self::invalid('invalidOption'),
            'multiselect'      => [$this->convertMultiselect($field, $value)],
            'password'         => $this->convertPassword($field, $value, $mode),
            default            => is_scalar($value) ? [is_bool($value) ? (int) $value : (string) $value] : throw self::invalid('invalidText'),
        };
    }

    /**
     * Error d'un valor; el text és una clau de l'arxiu d'idioma.
     */
    private static function invalid(string $text): ApiException
    {
        return new ApiException(422, 'validation', lang('Kpapy.' . $text));
    }

    private function convertRelation(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $relation = $this->relations[$field];
        $decoded  = is_scalar($value) ? $this->decodeId((string) $value, $relation['table']) : null;

        return $decoded !== null && $this->relatedExists($relation, [$decoded]) ? $decoded : throw self::invalid('invalidRelation');
    }

    private function convertBool(mixed $value): int
    {
        if (! is_bool($value) && ! in_array($value, [0, 1, '0', '1', 'true', 'false'], true)) {
            throw self::invalid('invalidBool');
        }

        return in_array($value, [true, 1, '1', 'true'], true) ? 1 : 0;
    }

    private function convertDate(mixed $value, string $format): ?string
    {
        $date = is_string($value) ? $this->parseDate($value, $format) : null;

        return $date !== null || $value === '' ? $date : throw self::invalid('invalidDate');
    }

    private function convertMultiselect(string $field, mixed $value): ?string
    {
        $options = $this->typeOptions($field);

        if (is_array($value) && array_filter($value, static fn ($one): bool => ! is_scalar($one)) !== []) {
            throw self::invalid('invalidOption');
        }

        $values = is_array($value) ? array_values(array_map('strval', $value)) : $this->decodeMulti($value);

        if (array_diff($values, array_map('strval', array_keys((array) ($options['options'] ?? [])))) !== []) {
            throw self::invalid('invalidOption');
        }

        $values = array_values(array_unique($values));

        if ($values === []) {
            return ($this->meta[$field]['nullable'] ?? true) ? null : '';
        }

        return ($options['storage'] ?? 'json') === 'csv' ? implode(',', $values) : (string) json_encode($values, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Buida en editar: no es canvia.
     *
     * @return array{0: string}
     */
    private function convertPassword(string $field, mixed $value, string $mode): array
    {
        if (! is_string($value)) {
            throw self::invalid('invalidText');
        }

        if ($value === '' && $mode === 'edit') {
            return ['skip'];
        }

        return [($this->typeOptions($field)['hash'] ?? true) ? password_hash($value, PASSWORD_DEFAULT) : $value];
    }

    /**
     * @return list<string>
     */
    protected function convertNN(string $field, mixed $value): array
    {
        $nn = $this->relationsNN[$field];

        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            throw new ApiException(422, 'validation', lang('Kpapy.invalidRelation'));
        }

        $ids = [];

        foreach ($value as $code) {
            $decoded = is_scalar($code) ? $this->decodeId((string) $code, $nn['table']) : null;

            if ($decoded === null) {
                throw new ApiException(422, 'validation', lang('Kpapy.invalidRelation'));
            }

            $ids[] = $decoded;
        }

        $ids = array_values(array_unique($ids));

        if ($ids !== [] && ! $this->relatedExists($nn, $ids)) {
            throw new ApiException(422, 'validation', lang('Kpapy.invalidRelation'));
        }

        return $ids;
    }

    /**
     * Valors d'un camp traduït: un text (idioma de la petició) o un objecte {idioma: text}.
     *
     * @return array<string, mixed>
     */
    protected function convertTranslation(string $field, mixed $value): array
    {
        $locales = $this->translations['locales'];

        if (is_array($value)) {
            $result = [];

            foreach ($value as $locale => $text) {
                if (! in_array((string) $locale, $locales, true) || ($text !== null && ! is_scalar($text))) {
                    throw new ApiException(422, 'validation', lang('Kpapy.invalidTranslation'));
                }

                $result[(string) $locale] = $text === null ? null : (string) $text;
            }

            return $result;
        }

        if ($value !== null && ! is_scalar($value)) {
            throw new ApiException(422, 'validation', lang('Kpapy.invalidTranslation'));
        }

        return [$this->locale() ?? $this->localeChain()[0] => $value === null ? null : (string) $value];
    }

    /**
     * Els idiomes obligatoris han de tenir tots els camps (a l'alta) i no es poden buidar.
     *
     * @param array<string, array<string, mixed>> $tr
     *
     * @return array<string, list<string>>
     */
    protected function validateTranslations(array $tr, string $mode, ?string $id): array
    {
        if ($this->translations === null) {
            return [];
        }

        $errors   = [];
        $existing = $id !== null ? ($this->loadTranslations([$id])[$id] ?? []) : [];

        foreach ($this->inputFields($mode) as $field) {
            if (! $this->isTranslated($field)) {
                continue;
            }

            if (! $this->translationRequired($field)) {
                continue;
            }

            // Als idiomes obligatoris, el camp ha de tenir valor a l'alta i no es pot buidar en editar
            foreach ($this->translations['required'] as $locale) {
                $sent  = array_key_exists($locale, $tr[$field] ?? []);
                $value = $sent ? $tr[$field][$locale] : ($existing[$locale][$field] ?? null);

                if (($mode === 'add' || $sent) && ($value === null || trim((string) $value) === '')) {
                    $errors[$field][] = lang('Kpapy.translationRequired', [$locale]);
                }
            }
        }

        return $errors;
    }

    /**
     * Un camp traduït és obligatori si la columna de la taula de traduccions no admet NULL.
     */
    protected function translationRequired(string $field): bool
    {
        static $cache = [];

        $tr  = $this->translations;
        $key = $tr['table'] . '.' . $field;

        if (! array_key_exists($key, $cache)) {
            $cache[$key] = false;

            foreach ($this->db->getFieldData($tr['table']) as $column) {
                if ($column->name === $field) {
                    $cache[$key] = ! ($column->nullable ?? true) && ($column->default ?? null) === null;
                }
            }
        }

        return $cache[$key] || in_array($field, $this->required, true) || in_array('required', $this->rules[$field] ?? [], true);
    }

    /**
     * @param array<string, mixed> $relation
     * @param list<string>         $ids
     */
    protected function relatedExists(array $relation, array $ids): bool
    {
        $builder = $this->db->table($relation['table'])->whereIn($relation['pk'], $ids);

        foreach ($relation['where'] as $field => $value) {
            $builder->where($field, $value);
        }

        return $builder->countAllResults() === count(array_unique($ids));
    }

    /**
     * Valors d'igualtat de where(): s'imposen en escriure.
     *
     * @return array<string, mixed>
     */
    protected function scopeValues(): array
    {
        $values = [];

        foreach ($this->wheres as [$field, $value]) {
            // "taula.camp" de la mateixa taula és el mateix camp
            $field = str_starts_with($field, $this->table . '.') ? substr($field, strlen($this->table) + 1) : $field;

            if (! str_contains($field, ' ') && ! str_contains($field, '.') && (is_scalar($value) || $value === null)) {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /**
     * Concurrència optimista: If-Match ha de coincidir amb l'ETag actual.
     *
     * @param array<string, mixed> $row
     */
    protected function checkIfMatch(array $row): void
    {
        $header = $this->request->getHeaderLine('If-Match');

        if ($header === '') {
            if ($this->config->requireIfMatch) {
                throw ApiException::preconditionRequired();
            }

            return;
        }

        $tags = array_map('trim', explode(',', $header));

        if (! in_array('*', $tags, true) && ! in_array($this->etagFor($row), $tags, true)) {
            throw ApiException::preconditionFailed();
        }
    }

    // ------------------------------------------------------------------
    // Desar i esborrar
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed>                $data
     * @param array<string, list<string>>         $nn
     * @param array<string, array<string, mixed>> $tr
     * @param array<string, UploadedFile>         $files
     * @param array<string, mixed>|null           $old
     */
    protected function save(string $mode, ?string $id, ?array $old, array $data, array $nn, array $tr, array $files): string
    {
        $hook   = $mode === 'add' ? 'beforeInsert' : 'beforeUpdate';
        $result = $this->callHook($hook, $data, $id, $old);

        if ($result === false) {
            throw new ApiException(409, 'operation-failed');
        }

        if (is_string($result)) {
            throw new ApiException(422, 'validation', $result);
        }

        if (is_array($result)) {
            $data = $result;
        }

        // Un registre editat ha de continuar sent permès (p. ex. no es pot canviar el propietari)
        if ($mode === 'edit' && ! $this->can('edit', [...(array) $old, ...$data])) {
            throw ApiException::forbidden();
        }

        $this->warnOpenInput();
        $stored = [];

        try {
            // Dins del try: si falla el segon fitxer, el primer no queda orfe
            foreach ($files as $field => $file) {
                $stored[$field] = $this->storeUpload($field, $file, [...(array) $old, ...$data], $id);
                $data[$field]   = $stored[$field];
            }

            $this->db->transException(true)->transStart();
            $now = date('Y-m-d H:i:s');

            if ($mode === 'add') {
                if ($this->createdField !== null && ! array_key_exists($this->createdField, $data)) {
                    $data[$this->createdField] = $now;
                }

                if ($this->updatedField !== null) {
                    $data[$this->updatedField] = $now;
                }

                if ($this->model !== null) {
                    $id = (string) $this->model->skipValidation(true)->insert($data, true);
                } else {
                    $this->db->table($this->table)->insert($data);
                    $id = (string) ($data[$this->primaryKey] ?? $this->db->insertID());
                }
            } else {
                if ($this->updatedField !== null && ($data !== [] || $nn !== [] || $tr !== [])) {
                    $data[$this->updatedField] = $now;
                }

                if ($data !== []) {
                    $this->model !== null
                        ? $this->model->skipValidation(true)->update($id, $data)
                        : $this->db->table($this->table)->where($this->primaryKey, $id)->update($data);
                }
            }

            foreach ($nn as $field => $ids) {
                $this->syncNN($field, (string) $id, $ids);
            }

            if ($tr !== []) {
                $this->syncTranslations((string) $id, $tr);
            }

            $this->assertInScope((string) $id);
            $this->db->transComplete();
        } catch (Throwable $e) {
            $this->rollBack();

            foreach ($stored as $field => $path) {
                $this->removeFile($field, $path, $id, [...(array) $old, ...$data]);
            }

            throw $e;
        } finally {
            $this->db->transException(false);
        }

        // Fitxers substituïts
        foreach ($stored as $field => $path) {
            if ($old !== null && ! empty($old[$field]) && $old[$field] !== $path) {
                $this->removeFile($field, (string) $old[$field], (string) $id, $old);
            }
        }

        $this->callHook($mode === 'add' ? 'afterInsert' : 'afterUpdate', (string) $id, $data, $old);
        $this->callHook('afterWrite', $mode === 'add' ? 'insert' : 'update', (string) $id, $data, $old);

        return (string) $id;
    }

    /**
     * En desenvolupament, avisa que el client pot escriure tots els camps de la taula.
     */
    protected function warnOpenInput(): void
    {
        if (ENVIRONMENT === 'development' && $this->writeFields === null && $this->addFields === null && $this->editFields === null) {
            log_message('warning', '[kpapy] "{resource}" lets the client write every column of the table: list them with writeFields().', ['resource' => $this->getResource()]);
        }
    }

    /**
     * El registre desat ha de continuar dins de where(): si no, no es desa (403). S'executa dins
     * de la transacció i cobreix també les closures, els operadors i les columnes d'altres taules.
     */
    protected function assertInScope(string $id): void
    {
        if (($this->wheres !== [] || $this->whereCallbacks !== []) && $this->findRecord($id, 'with') === null) {
            throw ApiException::forbidden(lang('Kpapy.outOfScope'));
        }
    }

    /**
     * @param list<string> $ids
     */
    protected function syncNN(string $field, string $id, array $ids): void
    {
        $nn      = $this->relationsNN[$field];
        $builder = $this->db->table($nn['junction']);

        $builder->where($nn['thisKey'], $id)->delete();

        if ($ids !== []) {
            $this->db->table($nn['junction'])->insertBatch(array_map(static fn (string $other): array => [$nn['thisKey'] => $id, $nn['otherKey'] => $other], $ids));
        }
    }

    /**
     * @param array<string, array<string, mixed>> $tr camp => [idioma => valor]
     */
    protected function syncTranslations(string $id, array $tr): void
    {
        $t        = $this->translations;
        $byLocale = [];

        foreach ($tr as $field => $values) {
            foreach ($values as $locale => $value) {
                $byLocale[$locale][$field] = $value;
            }
        }

        foreach ($byLocale as $locale => $values) {
            $where  = [$t['fk'] => $id, $t['locale'] => $locale];
            $exists = $this->db->table($t['table'])->where($where)->countAllResults() > 0;
            $empty  = implode('', array_map('strval', $values)) === '';

            if ($exists) {
                $empty && ! in_array($locale, $t['required'], true)
                    ? $this->db->table($t['table'])->where($where)->delete()
                    : $this->db->table($t['table'])->where($where)->update($values);
            } elseif (! $empty) {
                $this->db->table($t['table'])->insert($where + $values);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function deleteRecord(string $id, array $row, bool $purge): void
    {
        $result = $this->callHook('beforeDelete', $id, $row, $purge);

        if ($result === false || is_string($result)) {
            throw new ApiException(409, 'operation-failed', is_string($result) ? $result : '');
        }

        if ($purge || ! $this->softDeletes) {
            $this->purgeRows($id);

            foreach ($this->types as $field => $type) {
                if (in_array($type['type'], ['upload', 'image'], true) && ! empty($row[$field]) && ($type['options']['deleteFiles'] ?? true)) {
                    $this->removeFile($field, (string) $row[$field], $id, $row);
                }
            }
        } else {
            $this->db->table($this->table)->where($this->primaryKey, $id)->update([$this->deletedField => date('Y-m-d H:i:s')]);
        }

        $this->callHook('afterDelete', $id, $row, $purge);
        $this->callHook('afterWrite', 'delete', $id, [], $row);
    }

    /**
     * Esborra el registre, les files de les relacions N-N i les traduccions, tot o res. Si una
     * clau forana ho impedeix, res no s'esborra i la resposta és 409.
     */
    protected function purgeRows(string $id): void
    {
        $this->db->transException(true)->transStart();

        try {
            foreach ($this->relationsNN as $nn) {
                $this->db->table($nn['junction'])->where($nn['thisKey'], $id)->delete();
            }

            if ($this->translations !== null) {
                $this->db->table($this->translations['table'])->where($this->translations['fk'], $id)->delete();
            }

            $this->db->table($this->table)->where($this->primaryKey, $id)->delete();
            $this->db->transComplete();
        } catch (Throwable $e) {
            $this->rollBack();

            throw self::isForeignKeyError($e) ? ApiException::conflict(lang('Kpapy.inUse')) : $e;
        } finally {
            $this->db->transException(false);
        }
    }

    /**
     * Desfà la transacció i en neteja l'estat: si no, CodeIgniter desfaria també, en silenci, les
     * següents de la petició. Dins d'una transacció de l'aplicació, l'estat és seu.
     */
    protected function rollBack(): void
    {
        $this->db->transRollback();

        if ((int) $this->db->transDepth === 0) {
            $this->db->resetTransStatus();
        }
    }

    /**
     * Un altre registre apunta al que es vol esborrar (MySQL, PostgreSQL, SQL Server i SQLite).
     */
    protected static function isForeignKeyError(Throwable $e): bool
    {
        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            if (in_array((int) $error->getCode(), [1217, 1451, 547], true) || stripos($error->getMessage(), 'foreign key') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function restoreRecord(string $id, array $row): void
    {
        if ($row[$this->deletedField] === null) {
            return;
        }

        $this->db->table($this->table)->where($this->primaryKey, $id)->update([$this->deletedField => null]);
        $this->callHook('afterRestore', $id, $row);
        $this->callHook('afterWrite', 'restore', $id, [], $row);
    }

    protected function callHook(string $name, mixed ...$args): mixed
    {
        return isset($this->hooks[$name]) ? ($this->hooks[$name])(...$args) : null;
    }

    // ------------------------------------------------------------------
    // Fitxers
    // ------------------------------------------------------------------

    protected function uploadOperation(string $id, string $field): ResponseInterface
    {
        if (! in_array($this->typeOf($field), ['upload', 'image'], true) || ! in_array($field, $this->inputFields('edit'), true)) {
            throw ApiException::notFound();
        }

        $old = $this->findRecord($id) ?? throw ApiException::notFound();

        if (! $this->can('edit', $old)) {
            throw ApiException::forbidden();
        }

        $file = $this->request->getFile($field) ?? $this->request->getFile('file');

        if (! $file instanceof UploadedFile || $file->getError() === UPLOAD_ERR_NO_FILE) {
            throw ApiException::validation([$field => [lang('Kpapy.fileMissing')]]);
        }

        if (($message = $this->checkUpload($field, $file, $id, $old)) !== null) {
            throw ApiException::validation([$field => [$message]]);
        }

        $this->save('edit', $id, $old, [], [], [], [$field => $file]);

        return $this->itemResponse($this->findRecord($id) ?? throw ApiException::notFound(), 200);
    }

    /**
     * Descàrrega d'un fitxer privat amb una URL signada (fileUrl()).
     */
    protected function downloadOperation(string $id, string $field): ResponseInterface
    {
        if (! in_array($this->typeOf($field), ['upload', 'image'], true) || in_array($field, $this->hidden, true)) {
            throw ApiException::notFound();
        }

        $expires   = (int) $this->request->getGet('expires');
        $signature = (string) $this->request->getGet('signature');

        if ($expires < time() || ! hash_equals($this->fileSignature($id, $field, $expires), $signature)) {
            throw ApiException::forbidden(lang('Kpapy.invalidSignature'));
        }

        $row     = $this->findRecord($id) ?? throw ApiException::notFound();
        $path    = (string) ($row[$field] ?? '');
        $handler = $this->uploadHandler($field);
        $content = $path === '' || ! $handler instanceof UploadReader ? null : $handler->read($path, $field, $this->uploadContext($field, (string) $row[$this->primaryKey], $row));

        if ($content === null) {
            throw ApiException::notFound();
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream';

        return service('response')
            ->setHeader('Content-Type', $mime)
            ->setHeader('Content-Disposition', 'inline; filename="' . str_replace(['"', '\\', "\r", "\n"], '', basename($path)) . '"')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'private, max-age=' . max(0, $expires - time()))
            ->setBody($content);
    }

    /**
     * URL d'un fitxer: pública si el camp té 'url', o signada i temporal si és privat.
     *
     * @param array<string, mixed> $row
     */
    protected function fileUrl(string $field, string $path, array $row): ?string
    {
        if ($path === '') {
            return null;
        }

        $id      = (string) $row[$this->primaryKey];
        $handler = $this->uploadHandler($field);
        $public  = $handler->url($path, $field, $this->uploadContext($field, $id, $row));

        if ($public !== null) {
            return $public;
        }

        // Fitxer privat: URL signada cap a downloadOperation(), si el gestor el pot llegir
        if (! $handler instanceof UploadReader) {
            return null;
        }

        $expires = time() + $this->config->fileUrlLifetime;
        $expires -= $expires % 60;   // la mateixa URL durant un minut: el client la pot desar en memòria cau

        return $this->url($id, 'files/' . $field) . '?' . http_build_query(['expires' => $expires, 'signature' => $this->fileSignature($id, $field, $expires)]);
    }

    protected function fileSignature(string $id, string $field, int $expires): string
    {
        $key = Secret::key($this->config, 'api-file');

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $this->getResource() . "\0{$id}\0{$field}\0{$expires}", $key, true)), '+/', '-_'), '=');
    }

    protected function uploadDir(string|false $field): string
    {
        $options = $field === false ? [] : $this->typeOptions($field);

        return rtrim((string) ($options['path'] ?? $this->config->uploadPath . '/' . $this->table), '/\\');
    }

    /**
     * @param array<string, mixed>|null $record
     */
    protected function checkUpload(string $field, UploadedFile $file, ?string $id = null, ?array $record = null): ?string
    {
        $handler = $this->uploadHandler($field);

        if ($handler instanceof UploadValidator) {
            return $handler->validate($file, $field, $this->uploadContext($field, $id, (array) $record));
        }

        $options = $this->typeOptions($field);
        $allowed = (array) ($options['allowed'] ?? ($this->typeOf($field) === 'image' ? $this->config->imageAllowed : $this->config->uploadAllowed));
        $maxSize = (int) ($options['maxSize'] ?? $this->config->uploadMaxSize);

        if (! $file->isValid()) {
            return $file->getErrorString();
        }

        $extension = strtolower($file->getClientExtension());
        $guessed   = strtolower((string) $file->guessExtension());

        if (! in_array($extension, $allowed, true) || ($guessed !== '' && ! in_array($guessed, $allowed, true) && ! ($guessed === 'jpg' && $extension === 'jpeg'))) {
            return lang('Kpapy.fileType', [implode(', ', $allowed)]);
        }

        if ($file->getSizeByUnit('kb') > $maxSize) {
            return lang('Kpapy.fileSize', [$maxSize]);
        }

        if ($this->typeOf($field) === 'image' && ! str_starts_with((string) $file->getMimeType(), 'image/')) {
            return lang('Kpapy.fileType', [implode(', ', $allowed)]);
        }

        return null;
    }

    /**
     * Desa un fitxer amb el gestor del camp (UploadHandler) i retorna el valor de la columna.
     *
     * @param array<string, mixed> $data El registre (valors antics + nous)
     */
    protected function storeUpload(string $field, UploadedFile $file, array $data, ?string $id = null): string
    {
        return $this->uploadHandler($field)->store($file, $field, $this->uploadContext($field, $id, $data));
    }

    /**
     * Esborra un fitxer amb el gestor del camp.
     *
     * @param array<string, mixed> $record
     */
    protected function removeFile(string $field, string $path, ?string $id = null, array $record = []): void
    {
        if ($path === '') {
            return;
        }

        $this->uploadHandler($field)->delete($path, $field, $this->uploadContext($field, $id, $record));
    }

    /**
     * Gestor dels fitxers d'un camp: l'opció 'handler' del camp (classe o objecte) o
     * Config\Kpapy::$uploadHandler.
     */
    protected function uploadHandler(string $field): UploadHandler
    {
        if (isset($this->uploadHandlers[$field])) {
            return $this->uploadHandlers[$field];
        }

        $handler = $this->typeOptions($field)['handler'] ?? $this->config->uploadHandler;

        if (is_string($handler) && class_exists($handler)) {
            $handler = new $handler();
        }

        if (! $handler instanceof UploadHandler) {
            throw new RuntimeException(lang('Kpapy.exceptions.invalidUploadHandler', [$field]));
        }

        return $this->uploadHandlers[$field] = $handler;
    }

    /**
     * Context que reben els mètodes de UploadHandler.
     *
     * @param array<string, mixed> $record
     *
     * @return array{resource: string, table: string, id: string|null, record: array<string, mixed>, options: array<string, mixed>, type: string, config: \Kpapy\Config\Kpapy, api: \Kpapy\Resource}
     */
    protected function uploadContext(string $field, ?string $id, array $record): array
    {
        return [
            'resource' => $this->getResource(),
            'table'    => $this->table,
            'id'       => $id,
            'record'   => $record,
            'options'  => $this->typeOptions($field),
            'type'     => $this->typeOf($field),
            'config'   => $this->config,
            'api'      => $this,
        ];
    }
}
