<?php

namespace App\Livewire\Company;

use App\Contracts\SmsSender;
use App\Enums\Permission;
use App\Enums\StaffRole;
use App\Imports\StaffImport;
use App\Livewire\Concerns\ActsForCompany;
use App\Livewire\Concerns\HandlesImport;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\AuditLog;
use App\Models\Scopes\CompanyScope;
use App\Models\Staff;
use App\Models\TechTeam;
use App\Rules\ValidPhoneNumber;
use App\Support\PhoneNumber;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Exploitation · Chauffeurs & convoyeurs (et techniciens).
 *
 * Convoyeurs et techniciens se connectent à l'app pro avec leur seul numéro de téléphone : un code leur est envoyé
 * par SMS à chaque connexion, sans mot de passe. À l'enregistrement, ils reçoivent un SMS d'invitation (bouton
 * « Renvoyer l'invitation » ensuite) ; désactivés, ils sont déconnectés et ne reçoivent plus de code.
 */
class StaffTable extends Component
{
    use ActsForCompany, HandlesImport, ManagesRecords;

    #[Url(except: '')]
    public string $roleFilter = '';

    public string $role = 'convoyeur';

    public string $first_name = '';

    public string $last_name = '';

    public string $phone = '';

    public string $employee_number = '';

    public ?int $tech_team_id = null;

    public bool $is_active = true;

    /** @var array{name: string, phone: string, sms_sent: bool}|null dernière invitation envoyée (bandeau de confirmation) */
    public ?array $issuedCredentials = null;

    private SmsSender $sms;

    protected function permission(): Permission
    {
        return $this->managedByAdmin() ? Permission::CompaniesManage : Permission::StaffView;
    }

    protected function managePermission(): Permission
    {
        return $this->managedByAdmin() ? Permission::CompaniesManage : Permission::StaffManage;
    }

    /**
     * Ouvert aussi par l'admin pour une compagnie choisie (Compagnies › ⋯).
     */
    public function boot(SmsSender $sms): void
    {
        $this->sms = $sms;
    }

    public function mount(?int $companyId = null): void
    {
        $this->actForCompany($companyId);
    }

    protected function importClass(): string
    {
        return StaffImport::class;
    }

    protected function importAuditAction(): string
    {
        return 'staff_imported';
    }

    protected function templateFileName(): string
    {
        return 'modele-import-personnel.xlsx';
    }

    public function updatedRoleFilter(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorizeManage();
        $this->reset(['role', 'first_name', 'last_name', 'phone', 'employee_number', 'tech_team_id', 'is_active', 'editingId']);
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $staffId): void
    {
        $this->authorizeManage();
        $staff = Staff::query()->findOrFail($staffId);
        $this->resetValidation();
        $this->editingId = $staff->id;
        $this->role = $staff->role->value;
        $this->first_name = $staff->first_name;
        $this->last_name = $staff->last_name;
        $this->phone = $staff->phone;
        $this->employee_number = (string) $staff->employee_number;
        $this->tech_team_id = $staff->tech_team_id;
        $this->is_active = $staff->is_active;
        $this->showForm = true;
    }

    public function save(): void
    {
        $this->authorizeManage();
        $companyId = CompanyScope::currentCompanyId();

        $this->validate([
            'role' => ['required', Rule::enum(StaffRole::class)],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'phone' => ['required', 'string', new ValidPhoneNumber],
            'employee_number' => ['nullable', 'string', 'max:40', Rule::unique('staff', 'employee_number')->where('company_id', $companyId)->ignore($this->editingId)],
            'tech_team_id' => ['nullable', Rule::exists('tech_teams', 'id')->where('company_id', $companyId)],
            'is_active' => ['boolean'],
        ], attributes: ['role' => 'fonction', 'first_name' => 'prénom', 'last_name' => 'nom', 'employee_number' => 'matricule', 'tech_team_id' => 'équipe']);

        $phone = PhoneNumber::parse($this->phone)->e164;

        $duplicate = Staff::query()->withoutGlobalScopes()
            ->where('phone', $phone)
            ->when($this->editingId !== null, fn ($query) => $query->whereKeyNot($this->editingId))
            ->exists();

        if ($duplicate) {
            $this->addError('phone', 'Ce numéro est déjà attribué à un membre du personnel.');

            return;
        }

        $previousPhone = $this->editingId !== null ? Staff::query()->find($this->editingId)?->phone : null;

        $staff = Staff::query()->updateOrCreate(['id' => $this->editingId], [
            'role' => $this->role,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'phone' => $phone,
            'employee_number' => $this->employee_number ?: null,
            'tech_team_id' => $this->role === StaffRole::Technician->value ? $this->tech_team_id : null,
            'is_active' => $this->is_active,
        ]);

        if (! $staff->is_active) {
            $staff->tokens()->delete();
        }

        // Invitation : à la création d'un membre qui se connecte à l'app pro, ou quand son numéro change.
        if ($staff->canSignIn() && ($staff->wasRecentlyCreated || $previousPhone !== $staff->phone)) {
            $this->invite($staff);
        }

        $this->showForm = false;
        $this->notify($this->editingId ? "{$staff->fullName()} mis à jour." : "{$staff->fullName()} ajouté.");
    }

    /**
     * Renvoie le SMS d'invitation (nouveau téléphone, application à réinstaller, membre importé par Excel).
     */
    public function resendInvitation(int $staffId): void
    {
        $this->authorizeManage();
        $staff = Staff::query()->findOrFail($staffId);
        abort_unless($staff->canSignIn(), 400);

        $this->invite($staff);
    }

    public function dismissCredentials(): void
    {
        $this->issuedCredentials = null;
    }

    /**
     * SMS d'invitation : se connecter à l'app pro avec ce numéro, un code arrivera par SMS. Aucun mot de passe.
     */
    private function invite(Staff $staff): void
    {
        $sms = $this->sms->send(PhoneNumber::parse($staff->phone), sprintf(
            'ACCES TRANS Pro : bonjour %s, vous êtes inscrit comme %s. Connectez-vous à l\'application ACCES TRANS Pro (ou sur %s/pro) avec votre numéro %s : un code vous sera envoyé par SMS.',
            $staff->first_name,
            mb_strtolower($staff->role->label()),
            preg_replace('#^https?://#', '', rtrim((string) config('app.url'), '/')),
            preg_replace('/^\+225/', '', $staff->phone),
        ));
        AuditLog::record('staff_invited', $staff);

        $this->issuedCredentials = [
            'name' => $staff->fullName(),
            'phone' => $staff->phone,
            'sms_sent' => ! $sms->failed(),
        ];
    }

    public function render(): View
    {
        $counts = Staff::query()->selectRaw('role, count(*) as total')->groupBy('role')->pluck('total', 'role');

        return view('livewire.company.staff-table', [
            'members' => Staff::query()
                ->with('techTeam')
                ->when($this->roleFilter !== '', fn ($query) => $query->where('role', $this->roleFilter))
                ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->whereRaw("lower(first_name || ' ' || last_name) like ?", [$this->searchTerm()])
                    ->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $this->search).'%')
                    ->orWhereRaw('lower(coalesce(employee_number, \'\')) like ?', [$this->searchTerm()])))
                ->orderBy('last_name')
                ->paginate(20),
            'counts' => $counts,
            'roles' => StaffRole::options(),
            'teams' => TechTeam::query()->orderBy('code')->pluck('code', 'id')->all(),
        ]);
    }
}
