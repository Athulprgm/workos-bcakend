<?php

namespace App\Http\Requests\Projects;

use App\Enums\ProjectStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('project'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'workspace_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('workspaces', 'id')->where('user_id', $this->user()->id),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'status' => ['sometimes', Rule::enum(ProjectStatus::class)],
            'priority' => ['sometimes', 'nullable', 'string', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'tech_stack' => ['sometimes', 'nullable', 'array', 'max:30'],
            'tech_stack.*' => ['string', 'max:60'],
            'repository_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'milestones' => ['sometimes', 'nullable', 'array'],
            'archived_at' => ['sometimes', 'nullable', 'date'],
            'testing_url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'testing_base_url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'testing_modules' => ['sometimes', 'nullable', 'array', 'max:100'],
            'testing_modules.*' => ['string', 'max:120'],
            'testing_credentials' => ['sometimes', 'nullable', 'array'],
            'testing_credentials.accounts' => ['sometimes', 'array', 'list', 'max:50'],
            'testing_credentials.accounts.*' => ['required', 'array:label,username,password'],
            'testing_credentials.accounts.*.label' => ['required', 'string', 'max:120'],
            'testing_credentials.accounts.*.username' => ['nullable', 'string', 'max:255'],
            'testing_credentials.accounts.*.password' => ['nullable', 'string', 'max:1000'],
            'testing_credentials.username' => ['nullable', 'string', 'max:255'],
            'testing_credentials.password' => ['nullable', 'string', 'max:1000'],
            'testing_notes' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ];
    }
}
