<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(AccessControlSeeder::class);
        $this->call(CashControlSeeder::class);
        $this->call(ReceiptControlSeeder::class);
        $this->call(RegistrationControlSeeder::class);
        $this->call(CfpControlSeeder::class);
        $this->call(ReportControlSeeder::class);
        $this->call(DteHistoryControlSeeder::class);
        $this->call(RequisitionControlSeeder::class);
    }
}
