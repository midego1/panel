<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use App\Support\Updates\PanelBackups;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class DeleteWorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('delete', $this->workspace());
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', Rule::in([$this->workspace()->slug])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirmation.required' => 'Type '.$this->workspace()->slug.' to confirm.',
            'confirmation.in' => 'That doesn’t match. Type '.$this->workspace()->slug.' to confirm.',
        ];
    }

    /**
     * Deleting the workspace deletes its backup destinations, so it waits
     * while ServerOS's own backups go to one of them.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (($why = PanelBackups::blocksDeleting($this->workspace())) !== null) {
                $validator->errors()->add('confirmation', $why);
            }
        }];
    }

    private function workspace(): Workspace
    {
        /** @var Workspace */
        return $this->route('workspace');
    }
}
