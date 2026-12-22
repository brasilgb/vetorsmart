<?php

namespace App\Support;

/**
 * Chat of the commercial landing page (VetorChat, from VetorLeads). The key is public: it only identifies the widget.
 * Company sites never load it; they have their own assistant.
 */
class SalesChat
{
    /**
     * @return array{widget_key: string, script_url: string}|null
     */
    public static function config(): ?array
    {
        $key = (string) config('services.vetorchat.widget_key');
        $url = (string) config('services.vetorchat.script_url');

        return preg_match('/^[A-Za-z0-9]{48}$/', $key) === 1 && preg_match('#^https://[a-z0-9.-]+/widget\.js$#i', $url) === 1
            ? ['widget_key' => $key, 'script_url' => $url]
            : null;
    }

    /**
     * Origin the Content Security Policy must allow on the landing page.
     */
    public static function origin(): ?string
    {
        $config = self::config();

        return $config === null ? null : substr($config['script_url'], 0, -strlen('/widget.js'));
    }
}
