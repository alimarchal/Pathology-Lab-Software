<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Addendum 26: one mobile number, many patients. A household (company level) groups the people who share a phone number.
// The phone itself stays encrypted on each patient; the household only keeps the keyed blind index so a phone search finds the whole family.
// The phone is NOT unique anywhere: not on patients, not on households (two unrelated households may share an office or shop number).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE households (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    name varchar(150),
    phone_bidx char(64),
    primary_patient_id uuid,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id)
);
-- deliberately NOT unique
CREATE INDEX households_phone_bidx_idx ON households (company_id, phone_bidx) WHERE phone_bidx IS NOT NULL AND deleted_at IS NULL;
CREATE INDEX households_primary_idx ON households (company_id, primary_patient_id) WHERE primary_patient_id IS NOT NULL;

-- relation = how the patient relates to the household's primary contact; is_guardian = this adult answers for the minors of the household.
ALTER TABLE patients
    ADD COLUMN household_id uuid,
    ADD COLUMN household_relation varchar(10) NOT NULL DEFAULT 'self' CHECK (household_relation IN ('self','spouse','child','parent','sibling','other')),
    ADD COLUMN is_guardian boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT patients_household_fk FOREIGN KEY (company_id, household_id) REFERENCES households (company_id, id);
CREATE INDEX patients_household_idx ON patients (company_id, household_id) WHERE household_id IS NOT NULL AND deleted_at IS NULL;
-- circular on purpose (the first member is created together with the household): checked at commit
ALTER TABLE households ADD CONSTRAINT households_primary_patient_fk FOREIGN KEY (company_id, primary_patient_id) REFERENCES patients (company_id, id) DEFERRABLE INITIALLY DEFERRED;
SQL);

        $this->backfill();
    }

    /** Existing patients with the same phone (blind index) become one household; the oldest registration is the primary contact. */
    private function backfill(): void
    {
        DB::table('patients')->whereNull('deleted_at')->whereNull('merged_into_id')->whereNotNull('phone_bidx')
            ->orderBy('company_id')->orderBy('phone_bidx')->orderBy('created_at')->orderBy('id')
            ->select(['id', 'company_id', 'phone_bidx', 'created_at'])
            ->chunk(2000, function ($rows) {
                static $open = []; // company|bidx => household id (a chunk boundary may cut a group in two)
                foreach ($rows as $p) {
                    $key = $p->company_id.'|'.$p->phone_bidx;
                    if (! isset($open[$key])) {
                        $open[$key] = Str::uuid7()->toString();
                        DB::table('households')->insert(['id' => $open[$key], 'company_id' => $p->company_id, 'phone_bidx' => $p->phone_bidx, 'primary_patient_id' => $p->id, 'created_at' => $p->created_at, 'updated_at' => now()]);
                        DB::table('patients')->where('id', $p->id)->update(['household_id' => $open[$key], 'household_relation' => 'self']);
                    } else {
                        DB::table('patients')->where('id', $p->id)->update(['household_id' => $open[$key], 'household_relation' => 'other']);
                    }
                }
            });
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE households DROP CONSTRAINT IF EXISTS households_primary_patient_fk;
DROP INDEX IF EXISTS patients_household_idx;
ALTER TABLE patients DROP CONSTRAINT IF EXISTS patients_household_fk, DROP COLUMN IF EXISTS household_id, DROP COLUMN IF EXISTS household_relation, DROP COLUMN IF EXISTS is_guardian;
DROP TABLE IF EXISTS households;
SQL);
    }
};
