<?php

return [
    'max_tool_iterations' => 5,
    'history_limit' => 20,
    // Poll-interval van de widget met open paneel. Zonder gesprek pollt de
    // widget helemaal niet; met gesprek en gesloten paneel geldt het trage interval.
    'poll_interval_ms' => 1500,
    'poll_interval_closed_ms' => 10000,
    'rate_limit_per_minute' => 15,
    // Daarnaast per IP-adres, over alle gesprekken heen. Ruim gekozen omdat een
    // kantoor achter één adres meerdere bezoekers kan hebben.
    'rate_limit_per_ip_per_minute' => 30,
    // Hoeveel nieuwe gesprekken één IP-adres per uur mag starten.
    'conversations_per_ip_per_hour' => 20,

    // Bezoeker-aanwezigheid (chat-overzicht/CMS/app): 'active' zolang de
    // widget-voorgrond-poll binnen dit venster verse activiteit toont.
    'presence_active_seconds' => 45,
    // Daarbuiten 'idle' zolang de site-brede presence-beacon nog binnen dit
    // venster pingt (tab op de achtergrond, nog op de site); anders 'away'.
    'presence_away_seconds' => 120,

    // Vraag de bezoeker om e-mail na zoveel seconden zonder nieuw bericht (inactiviteit).
    'ask_email_after_seconds' => 15,
    // Beschouw de bezoeker als 'offline' als de laatste activiteit ouder is dan dit;
    // agent-/AI-antwoorden gaan dan als e-mail (met hervat-knop) naar de bezoeker.
    'offline_reply_after_seconds' => 30,

    // Max verificatiepogingen voor orderstatus per conversatie.
    'order_lookup_max_attempts' => 5,

    // Met livechat_order_lookup_v2_enabled: hoeveel volwaardige pogingen om een
    // bestelling te vinden per bezoeker (gehashed IP) per uur, over alle gesprekken.
    'order_lookup_max_attempts_per_ip_per_hour' => 10,

    // Met livechat_safety_v2_enabled: plafonds op AI-antwoorden. Per site te
    // overschrijven met chat_ai_max_replies_per_conversation en
    // chat_ai_max_replies_per_site_per_day. 0 is geen plafond.
    'limits' => [
        'ai_replies_per_conversation' => 40,
        'ai_replies_per_site_per_day' => 1000,
    ],

    // Met livechat_rag_v2_enabled: grootte van de stukken tekst in de index
    // (tekens) en hoeveel stukken per record hooguit een embedding krijgen.
    'rag' => [
        'chunk_size' => 900,
        'chunk_overlap' => 150,
        'max_chunks_per_record' => 12,
        'excerpt_length' => 700,
    ],

    // Tijdzone van de vestiging voor openingstijden-evaluatie.
    'timezone' => 'Europe/Amsterdam',

    // Vat oudere berichten samen zodra een gesprek meer dan dit aantal berichten heeft.
    'summarize_after' => 30,
    // Aantal recente berichten dat altijd integraal meegaat.
    'summary_keep_recent' => 10,
    // Model voor samenvattingen (goedkoop).
    'summary_model' => 'claude-haiku-4-5-20251001',

    // Ruwe kostenschatting (USD per miljoen tokens; Anthropic rekent in USD).
    'cost_per_million_input' => 3.0,
    'cost_per_million_output' => 15.0,
    // Wisselkoers USD -> EUR voor de weergegeven kostenschatting.
    'usd_to_eur' => 0.92,

    // SSE token-streaming voor de widget (opt-in, default uit zodat fase-1 polling-tests groen blijven).
    'streaming' => false,

    // Web Push (bureaubladmeldingen voor medewerkers in het CMS).
    // Genereer sleutels met `php artisan chat:generate-web-push-keys` en zet ze in .env.
    // Zonder public+private key is de hele Web Push-laag inert.
    'web_push' => [
        'public_key' => env('LIVECHAT_WEBPUSH_PUBLIC_KEY'),
        'private_key' => env('LIVECHAT_WEBPUSH_PRIVATE_KEY'),
        // VAPID subject: een mailto: of https: URL die jouw dienst identificeert.
        'subject' => env('LIVECHAT_WEBPUSH_SUBJECT', 'mailto:info@dashed.nl'),
        // Named route voor de conversatie-deeplink waar een klik op de melding naartoe gaat.
        'conversation_route' => 'filament.dashed.resources.chat-conversations.view',
    ],
];
