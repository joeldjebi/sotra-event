<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Staff;
use App\Services\OtpService;
use App\Support\PhoneNumber;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Comptes de test pour la revue App Store / Google Play : pour chaque numéro de OTP_MASTER_PHONES, un spectateur au
 * profil complet (app spectateur) et un convoyeur de la compagnie choisie (app pro). Connexion par le code
 * passe-partout OTP_MASTER_CODE, sans SMS. Rejouable : un compte existant est réactivé, jamais dupliqué.
 */
#[Signature('store-review:accounts {--company= : Slug de la compagnie du convoyeur de test (facultatif s\'il n\'y en a qu\'une)}')]
#[Description('Crée les comptes de test des stores (numéros OTP_MASTER_PHONES, code OTP_MASTER_CODE)')]
class StoreReviewAccounts extends Command
{
    public function handle(OtpService $otp): int
    {
        $phones = collect((array) config('eventtrans.otp.master_phones'))
            ->filter(fn ($phone) => PhoneNumber::isValid((string) $phone))
            ->map(fn ($phone) => PhoneNumber::parse((string) $phone))
            ->filter(fn (PhoneNumber $phone) => $otp->isMasterPhone($phone))
            ->unique('e164')
            ->values();

        if ($phones->isEmpty()) {
            $this->error('Renseignez OTP_MASTER_CODE (6 chiffres) et OTP_MASTER_PHONES dans le .env, puis relancez la commande.');

            return self::FAILURE;
        }

        $company = $this->company();

        if ($company === null) {
            return self::FAILURE;
        }

        foreach ($phones as $phone) {
            $customer = Customer::query()->firstOrNew(['phone' => $phone->e164]);
            $customer->first_name = $customer->first_name ?: 'Compte';
            $customer->last_name = $customer->last_name ?: 'Test';
            $customer->save();

            $staff = Staff::query()->withoutGlobalScopes()->where('phone', $phone->e164)->first();

            if ($staff !== null && $staff->company_id !== $company->id) {
                $this->warn("{$phone->national()} : déjà enregistré comme personnel d'une autre compagnie, laissé tel quel.");
            } else {
                $staff ??= new Staff(['phone' => $phone->e164, 'company_id' => $company->id, 'first_name' => 'Compte', 'last_name' => 'Test']);
                $staff->fill(['role' => $staff->role === StaffRole::Technician ? StaffRole::Technician : StaffRole::Conveyor, 'is_active' => true])->save();
            }

            AuditLog::record('store_review_account_prepared', $customer, [], ['phone' => $phone->e164, 'company_id' => $company->id, 'via' => 'console']);
            $this->info("{$phone->national()} : app spectateur et app pro ({$company->name}) prêtes.");
        }

        $this->newLine();
        $this->line('Code à donner aux stores : '.config('eventtrans.otp.master_code').' (aucun SMS envoyé à ces numéros).');
        $this->line('Pour que le convoyeur de test voie une mission, mettez-le sur un départ depuis l\'espace compagnie.');

        return self::SUCCESS;
    }

    private function company(): ?Company
    {
        $slug = (string) $this->option('company');

        if ($slug !== '') {
            $company = Company::query()->where('slug', $slug)->first();

            if ($company === null) {
                $this->error("Aucune compagnie « {$slug} ».");
            }

            return $company;
        }

        $companies = Company::query()->orderBy('name')->get(['id', 'name', 'slug']);

        if ($companies->count() === 1) {
            return $companies->first();
        }

        $this->error('Précisez la compagnie avec --company=<slug>. Compagnies : '.($companies->pluck('slug')->implode(', ') ?: 'aucune'));

        return null;
    }
}
