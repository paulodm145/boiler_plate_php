<?php

namespace App\Repositories;

use App\Models\Setting;

/**
 * Configuracoes chave/valor da aplicacao (app/Views/admin/settings.php).
 * $defaults define o schema — so chaves listadas aqui sao aceitas em
 * all()/update(); adicione a chave nos dois lugares ao introduzir uma
 * nova configuracao.
 */
class SettingRepository extends Repository
{
    protected string $model = Setting::class;

    private $defaults = [
        'site_name' => 'App Boilerplate',
        'site_description' => 'Boilerplate de PHP puro (MVC hand-rolled, sem framework).',
        'smtp_host' => '',
        'smtp_port' => '587',
        'smtp_encryption' => 'tls',
        'smtp_username' => '',
        'smtp_password' => '',
        'smtp_from_address' => '',
        'smtp_from_name' => 'App Boilerplate',
    ];

    public function all(): array
    {
        $settings = $this->defaults;
        $rows = $this->query()->select('setting_key', 'setting_value')->toArray();

        foreach ($rows as $row) {
            if (array_key_exists($row['setting_key'], $settings)) {
                $settings[$row['setting_key']] = (string) $row['setting_value'];
            }
        }

        return $settings;
    }

    public function update(array $data): void
    {
        $current = $this->all();

        $settings = [
            'site_name' => $this->requiredText($data['site_name'] ?? '', $this->defaults['site_name']),
            'site_description' => trim((string) ($data['site_description'] ?? '')),
            'smtp_host' => trim((string) ($data['smtp_host'] ?? '')),
            'smtp_port' => trim((string) ($data['smtp_port'] ?? '')),
            'smtp_encryption' => $this->smtpEncryption((string) ($data['smtp_encryption'] ?? '')),
            'smtp_username' => trim((string) ($data['smtp_username'] ?? '')),
            'smtp_password' => $this->smtpPassword((string) ($data['smtp_password'] ?? ''), $current['smtp_password']),
            'smtp_from_address' => trim((string) ($data['smtp_from_address'] ?? '')),
            'smtp_from_name' => $this->requiredText($data['smtp_from_name'] ?? '', $this->defaults['smtp_from_name']),
        ];

        foreach ($settings as $key => $value) {
            $this->set($key, $value);
        }
    }

    private function smtpEncryption(string $value): string
    {
        return in_array($value, ['tls', 'ssl', 'none'], true) ? $value : 'tls';
    }

    private function smtpPassword(string $submitted, string $current): string
    {
        return trim($submitted) !== '' ? trim($submitted) : $current;
    }

    // Upsert depende do banco (ON DUPLICATE KEY / ON CONFLICT): fica no dialect, em SQL.
    private function set(string $key, string $value): void
    {
        $upsert = $this->database->dialect()->upsert(
            'settings',
            ['setting_key' => $key, 'setting_value' => $value],
            ['setting_key'],
            ['setting_value']
        );

        $this->database->execute($upsert['sql'], $upsert['params']);
    }

    private function requiredText(string $value, string $fallback): string
    {
        $value = trim($value);

        return $value !== '' ? $value : $fallback;
    }
}
