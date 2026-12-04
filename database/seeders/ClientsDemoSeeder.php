<?php

namespace Database\Seeders;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class ClientsDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new LogicException('ClientsDemoSeeder is disabled in production.');
        }

        // Primary contacts and primary contact methods require an active
        // transaction because their uniqueness checks use row locks.
        DB::transaction(function (): void {
            $this->seedDemoData();
        });
    }

    private function seedDemoData(): void
    {
        $company = Client::withoutEvents(fn () => Client::withArchived()->firstOrCreate(['reference' => 'DEMO-CLIENT-001'], ['type' => 'company']));
        $company->restoreArchived();
        $company->companyDetails()->firstOrCreate([], ['legal_name' => 'Entreprise Démonstration SARL', 'legal_form' => 'SARL', 'share_capital' => 10000]);
        $establishment = ClientEstablishment::withArchived()->firstOrCreate(['client_id' => $company->id, 'name' => 'Siège social'], ['is_head_office' => true]);
        $establishment->restoreArchived();

        $contact = ClientContact::withArchived()->firstOrCreate(['client_establishment_id' => $establishment->id, 'last_name' => 'Martin'], ['first_name' => 'Camille', 'job_title' => 'Direction', 'is_primary' => true]);
        $contact->restoreArchived();
        ClientContactMethod::withArchived()->firstOrCreate(['client_contact_id' => $contact->id, 'channel' => 'email', 'type' => 'professional'], ['value' => 'camille.martin@example.test', 'is_primary' => true]);

        $function = ClientContactFunction::firstOrCreate(['code' => 'DEMO_DECISION'], ['name' => 'Décideur', 'is_active' => true]);
        $contact->functionAssignments()->firstOrCreate(['client_contact_function_id' => $function->id], ['is_primary' => true]);

        $address = ClientAddress::withArchived()->firstOrCreate(['client_establishment_id' => $establishment->id, 'line_1' => '1 rue de la Démonstration'], ['postal_code' => '85600', 'city' => 'Montaigu-Vendée', 'country_code' => 'FR', 'country' => 'France']);
        $address->restoreArchived();
        $type = ClientAddressType::withArchived()->firstOrCreate(['code' => 'DEMO_BILLING'], ['name' => 'Facturation', 'is_system' => false, 'is_active' => true]);
        $type->restoreArchived();
        $address->typeAssignments()->firstOrCreate(['client_address_type_id' => $type->id], ['is_primary' => true]);

        $individual = Client::withoutEvents(fn () => Client::withArchived()->firstOrCreate(['reference' => 'DEMO-CLIENT-002'], ['type' => 'individual']));
        $individual->restoreArchived();
        $individual->individualDetails()->firstOrCreate([], ['title' => 'Mme', 'first_name' => 'Alex', 'last_name' => 'Exemple']);
        ClientContact::withArchived()->firstOrCreate(['client_id' => $individual->id, 'last_name' => 'Exemple'], ['first_name' => 'Alex', 'is_primary' => true]);
        $individual->notes()->firstOrCreate(['content' => 'Fiche de démonstration — données fictives uniquement.'], ['user_id' => User::query()->value('id'), 'noted_at' => now()]);

        $archived = Client::withoutEvents(fn () => Client::withArchived()->firstOrCreate(['reference' => 'DEMO-CLIENT-003'], ['type' => 'company']));
        $archived->archive();
    }
}
