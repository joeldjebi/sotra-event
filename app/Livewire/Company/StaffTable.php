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
use App\Support\StaffPassword;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Exploitation · Chauffeurs & convoyeurs (et techniciens).
 *
 * Convoyeurs et techniciens se connectent à l'app pro avec leur téléphone et un mot de passe de 8 chiffres fixé
 * ici par la compagnie (saisi ou généré). Les accès leur sont envoyés par SMS ; le changer à la première connexion
 * leur est proposé, sans être imposé. Le mot de passe est masqué dans le journal des SMS.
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

    /** Mot de passe de l'app pro (8 chiffres) : obligatoire à la création, vide à la modification pour le garder. */
    public string $password = '';

    /** Feuille « Nouveau mot de passe » d'un membre existant. */
    public bool $showPassword = false;

    public ?int $passwordStaffId = null;

    /** @var array{name: string, phone: string, password: string|null, sms_sent: bool}|null accès envoyés ; mot de passe affiché seulement si le SMS n'est pas parti */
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
        $this->reset(['role', 'first_name', 'last_name', 'phone', 'employee_number', 'tech_team_id', 'is_active', 'editingId', 'password']);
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
        $this->password = '';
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
            'password' => $this->passwordRules(),
        ], attributes: ['role' => 'fonction', 'first_name' => 'prénom', 'last_name' => 'nom', 'employee_number' => 'matricule', 'tech_team_id' => 'équipe', 'password' => 'mot de passe']);

        $phone = PhoneNumber::parse($this->phone)->e164;

        $duplicate = Staff::query()->withoutGlobalScopes()
            ->where('phone', $phone)
            ->when($this->editingId !== null, fn ($query) => $query->whereKeyNot($this->editingId))
            ->exists();

        if ($duplicate) {
            $this->addError('phone', 'Ce numéro est déjà attribué à un membre du personnel.');

            return;
        }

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

        if ($staff->canSignIn() && $this->password !== '') {
            $this->issuePassword($staff, $this->password);
        }

        $this->password = '';
        $this->showForm = false;
        $this->notify($this->editingId ? "{$staff->fullName()} mis à jour." : "{$staff->fullName()} ajouté.");
    }

    /**
     * Mot de passe proposé (8 chiffres), modifiable avant l'enregistrement.
     */
    public function generatePassword(): void
    {
        $this->password = StaffPassword::generate();
        $this->resetValidation('password');
    }

    /**
     * Nouveau mot de passe (oubli, import Excel, compte sans mot de passe) : saisi ou généré par la compagnie.
     */
    public function changePassword(int $staffId): void
    {
        $this->authorizeManage();
        $staff = Staff::query()->findOrFail($staffId);
        abort_unless($staff->canSignIn(), 400);

        $this->passwordStaffId = $staff->id;
        $this->password = '';
        $this->resetValidation();
        $this->showPassword = true;
    }

    public function savePassword(): void
    {
        $this->authorizeManage();
        $staff = Staff::query()->findOrFail($this->passwordStaffId);
        abort_unless($staff->canSignIn(), 400);

        $this->validate(['password' => ['required', 'string', ...StaffPassword::rules()]], attributes: ['password' => 'mot de passe']);

        $this->issuePassword($staff, $this->password);
        $this->reset(['showPassword', 'passwordStaffId', 'password']);
        $this->notify("Nouveau mot de passe pour {$staff->fullName()} : ses appareils sont déconnectés.");
    }

    public function dismissCredentials(): void
    {
        $this->issuedCredentials = null;
    }

    /**
     * Obligatoire pour créer un convoyeur ou un technicien actif ; facultatif en modification (vide : inchangé ;
     * un compte sans mot de passe en reçoit un par le bouton « Mot de passe »).
     *
     * @return list<mixed>
     */
    private function passwordRules(): array
    {
        $role = StaffRole::tryFrom($this->role);

        if ($role === null || ! $role->canSignIn()) {
            return ['nullable'];
        }

        return [$this->editingId === null && $this->is_active ? 'required' : 'nullable', 'string', ...StaffPassword::rules()];
    }

    /**
     * Enregistre le mot de passe, déconnecte les appareils et envoie les accès par SMS (mot de passe ensuite masqué
     * dans le journal des SMS). Si le SMS ne part pas, les accès s'affichent une fois à l'écran.
     */
    private function issuePassword(Staff $staff, string $password): void
    {
        $staff->tokens()->delete();
        $staff->forceFill(['password' => $password, 'must_change_password' => false, 'password_change_suggested' => true])->save();
        AuditLog::record('staff_password_issued', $staff);

        $sms = $this->sms->send(PhoneNumber::parse($staff->phone), sprintf(
            'ACCES TRANS Pro : bonjour %s, votre accès %s est prêt. Identifiant : votre numéro %s. Mot de passe : %s. Vous pourrez le changer dans l\'application.',
            $staff->first_name,
            mb_strtolower($staff->role->label()),
            preg_replace('/^\+225/', '', $staff->phone),
            $password,
        ));
        $sms->forceFill(['body' => str_replace($password, str_repeat('•', StaffPassword::LENGTH), $sms->body)])->save();

        $this->issuedCredentials = [
            'name' => $staff->fullName(),
            'phone' => $staff->phone,
            'password' => $sms->failed() ? $password : null,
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
