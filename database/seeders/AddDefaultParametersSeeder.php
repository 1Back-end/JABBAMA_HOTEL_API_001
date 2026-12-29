<?php

namespace Database\Seeders;

use App\Models\SettingRestaurant;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class AddDefaultParametersSeeder extends Seeder
{
    public function run(): void
    {
        $defaultSettings = [
            [
                'key' => 'logout_period',
                'description' => "Durée (en minutes) avant déconnexion automatique d'un utilisateur sur l'interface de facturation",
                'value' => '15',
            ],
            [
                'key' => 'report_cutoff_hour',
                'description' => "Heure de bascule des rapports (format HH:MM, ex. 03:00 pour 03h00 du matin)",
                'value' => '03:00',
            ],
        ];

        $userId = User::first()?->id;

        foreach ($defaultSettings as $setting) {
            SettingRestaurant::updateOrCreate(
                ['key' => $setting['key']],
                [
                    'description' => $setting['description'],
                    'value' => $setting['value'],
                    'is_active' => true,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]
            );
        }

        $this->command->info("✅ Paramètres par défaut créés avec code et is_active !");
    }
}
