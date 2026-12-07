<?php

namespace App\Livewire\Concerns;

use App\Services\Contaduria\WorkspaceModuleRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait InteractsWithWorkspace
{
    #[Locked]
    public string $workspaceId = '';

    #[Locked]
    public string $panelId = '';

    #[Locked]
    public string $moduleSlug = '';

    #[Locked]
    public bool $denied = false;

    #[Locked]
    public string $mode = 'list';

    #[Locked]
    public string $notice = '';

    #[Locked]
    public string $noticeKind = 'info';

    public array $form = [];

    public function hydrateInteractsWithWorkspace(): void
    {
        $this->denied = ! app(WorkspaceModuleRegistry::class)->allowed(auth()->user(), $this->moduleSlug);
        if ($this->denied) {
            $this->form = [];
            $this->mode = 'list';
            $this->resetValidation();
            $this->dispatch('workspace-permission-lost', workspaceId: $this->workspaceId, panelId: $this->panelId);
        }
    }

    public function callInteractsWithWorkspace(string $methodName, array $params, callable $returnEarly): void
    {
        if ($this->denied) {
            $returnEarly(false);
        }
    }

    protected function mountPanel(string $workspaceId, string $panelId, string $moduleSlug): void
    {
        abort_unless(preg_match('/^[a-zA-Z0-9-]{1,80}$/D', $workspaceId) && in_array($panelId, ['left', 'right'], true), 422);
        app(WorkspaceModuleRegistry::class)->authorize(auth()->user(), $moduleSlug);
        $this->workspaceId = $workspaceId;
        $this->panelId = $panelId;
        $this->moduleSlug = $moduleSlug;
    }

    protected function authorizePanel(string $action = 'ver'): void
    {
        app(WorkspaceModuleRegistry::class)->authorize(auth()->user(), $this->moduleSlug);
        Gate::authorize('contaduria.'.$this->moduleSlug.'.'.$action);
    }

    public function panelScope(): string
    {
        return $this->workspaceId.'-'.$this->panelId;
    }

    protected function panelNotice(string $message, string $kind = 'success'): void
    {
        $this->notice = $message;
        $this->noticeKind = $kind;
        $this->dispatch('workspace-notice', workspaceId: $this->workspaceId, panelId: $this->panelId);
    }

    protected function panelErrors(ValidationException $error): bool
    {
        foreach ($error->errors() as $field => $messages) {
            $this->addError('form.'.$field, $messages[0]);
        }
        $this->panelNotice(collect($error->errors())->flatten()->implode(' '), 'error');

        return false;
    }

    protected function panelChanged(string $operation): void
    {
        $this->dispatch('workspace-catalog-changed', workspaceId: $this->workspaceId, panelId: $this->panelId, catalog: $this->moduleSlug, operation: $operation);
    }
}
