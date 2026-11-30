<?php

namespace App\Http\Requests\Projects;

use App\Enums\ProjectStatus;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Project::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'workspace_id' => [
                'nullable',
                'integer',
                Rule::exists('workspaces', 'id')->where('user_id', $this->user()->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'status' => ['nullable', Rule::enum(ProjectStatus::class)],
            'priority' => ['nullable', 'string', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'tech_stack' => ['nullable', 'array', 'max:30'],
            'tech_stack.*' => ['string', 'max:60'],
            'repository_url' => ['nullable', 'url', 'max:2048'],
            'start_date' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'milestones' => ['nullable', 'array'],
            'testing_url' => ['nullable', 'url:http,https', 'max:2048'],
            'testing_base_url' => ['nullable', 'url:http,https', 'max:2048'],
            'testing_modules' => ['nullable', 'array', 'max:100'],
            'testing_modules.*' => ['string', 'max:120'],
            'testing_credentials' => ['nullable', 'array'],
            'testing_credentials.accounts' => ['sometimes', 'array', 'list', 'max:50'],
            'testing_credentials.accounts.*' => ['required', 'array:label,username,password'],
            'testing_credentials.accounts.*.label' => ['required', 'string', 'max:120'],
            'testing_credentials.accounts.*.username' => ['nullable', 'string', 'max:255'],
            'testing_credentials.accounts.*.password' => ['nullable', 'string', 'max:1000'],
            'testing_credentials.username' => ['nullable', 'string', 'max:255'],
            'testing_credentials.password' => ['nullable', 'string', 'max:1000'],
            'testing_notes' => ['nullable', 'string', 'max:20000'],
        ];
    }
}
