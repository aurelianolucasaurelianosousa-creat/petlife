<?php

namespace App\Modules\Focus\Http\Requests;

use App\Modules\Focus\Enums\FocusSessionCategory;
use App\Modules\Focus\Enums\FocusSessionDuration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartFocusSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $userId = $this->user()?->getAuthIdentifier();

        return [
            'category' => ['required', 'string', Rule::enum(FocusSessionCategory::class)],
            'duration_minutes' => [
                'required',
                'integer',
                Rule::in(array_map(
                    fn (FocusSessionDuration $duration): int => $duration->value,
                    FocusSessionDuration::cases(),
                )),
            ],
            'task_id' => [
                'nullable',
                'integer',
                Rule::exists('tasks', 'id')->where(
                    fn ($query) => $query->where('user_id', $userId),
                ),
            ],
        ];
    }
}
