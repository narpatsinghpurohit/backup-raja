<?php

namespace App\Http\Requests;

use App\Models\BackupPair;
use App\Models\Connection;
use App\Services\Pairs\PairConnector;
use Closure;
use Cron\CronExpression;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BackupPairRequest extends FormRequest
{
    /** MongoDB's own rule for database names. */
    public const DATABASE_NAME = '/^[^\/\\\\. "$*<>:|?\x00-\x1f]{1,63}$/u';

    public function authorize(): bool
    {
        $pair = $this->route('pair');

        return ! $pair || $pair->user_id === $this->user()->id;
    }

    public function rules(): array
    {
        $ownConnection = fn (array $types) => Rule::exists('connections', 'id')
            ->where('user_id', $this->user()->id)
            ->whereIn('type', $types);

        return [
            'name' => ['required', 'string', 'max:255'],
            'source_connection_id' => ['required', 'integer', $ownConnection(Connection::SOURCE_TYPES)],
            'destination_connection_id' => ['required', 'integer', $ownConnection(PairConnector::DESTINATION_TYPES)],
            'scope' => ['required', Rule::in([BackupPair::SCOPE_ALL, BackupPair::SCOPE_SELECTED])],
            'databases' => ['exclude_unless:scope,'.BackupPair::SCOPE_SELECTED, 'required', 'array', 'min:1'],
            'databases.*' => ['string', 'distinct', 'not_in:admin,config,local', 'regex:'.self::DATABASE_NAME],
            'include_users' => ['boolean'],
            'is_scheduled' => ['required', 'boolean'],
            'frequency' => ['nullable', 'required_if_accepted:is_scheduled', Rule::in(BackupPair::FREQUENCIES)],
            'time' => ['nullable', 'required_if:frequency,daily,weekly,monthly', 'date_format:H:i'],
            'weekday' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:0,6'],
            'month_day' => ['nullable', 'required_if:frequency,monthly', 'integer', 'between:1,28'],
            'cron_expression' => [
                'nullable',
                'exclude_unless:frequency,custom',
                'required_if:frequency,custom',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail) {
                    if (! is_string($value) || ! CronExpression::isValidExpression($value)) {
                        $fail('Enter a valid cron expression, for example 0 2 * * 1-5.');
                    }
                },
            ],
            'retention_count' => ['nullable', 'integer', 'between:1,10000'],
            'retention_days' => ['nullable', 'integer', 'between:1,10000'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Give this pair a name.',
            'source_connection_id.*' => 'Choose what to back up.',
            'destination_connection_id.*' => 'Choose where to save it.',
            'databases.required' => 'Tick at least one database.',
            'databases.*.*' => 'One of these is not a valid database name.',
            'time.*' => 'Enter a time.',
            'cron_expression.required_if' => 'Enter a cron expression, for example 0 2 * * 1-5.',
            'retention_count.*' => 'Enter how many backups to keep.',
            'retention_days.*' => 'Enter how many days to keep backups.',
        ];
    }

    /**
     * The validated input as columns of a pair.
     */
    public function pairAttributes(): array
    {
        $data = $this->validated();
        $isMongo = Connection::find($data['source_connection_id'])->type === 'mongodb';

        return [
            'name' => $data['name'],
            'source_connection_id' => $data['source_connection_id'],
            'destination_connection_id' => $data['destination_connection_id'],
            'scope' => $isMongo ? $data['scope'] : BackupPair::SCOPE_ALL,
            'databases' => $isMongo ? $data['databases'] ?? null : null,
            'include_users' => $isMongo && ($data['include_users'] ?? false),
            'is_scheduled' => $data['is_scheduled'],
            'frequency' => $data['frequency'] ?? null,
            'cron_expression' => $this->cronExpression($data),
            'retention_count' => $data['retention_count'] ?? null,
            'retention_days' => $data['retention_days'] ?? null,
        ];
    }

    private function cronExpression(array $data): ?string
    {
        [$hour, $minute] = array_map('intval', explode(':', $data['time'] ?? '0:0'));

        return match ($data['frequency'] ?? null) {
            'hourly' => '0 * * * *',
            'daily' => "{$minute} {$hour} * * *",
            'weekly' => "{$minute} {$hour} * * {$data['weekday']}",
            'monthly' => "{$minute} {$hour} {$data['month_day']} * *",
            'custom' => $data['cron_expression'],
            default => null,
        };
    }
}
