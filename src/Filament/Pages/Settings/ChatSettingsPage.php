<?php

namespace Dashed\DashedLivechat\Filament\Pages\Settings;

use Dashed\DashedLivechat\Support\ChatFeatures;

use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Dashed\DashedCore\Classes\Sites;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Forms\Components\ColorPicker;
use Filament\Schemas\Contracts\HasSchemas;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedCore\Traits\HasSettingsPermission;
use Filament\Schemas\Concerns\InteractsWithSchemas;

class ChatSettingsPage extends Page implements HasSchemas
{
    use \Dashed\DashedCore\Filament\Concerns\TranslatesPageLabels;
    use InteractsWithSchemas;
    use HasSettingsPermission;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Chat';

    protected string $view = 'dashed-core::settings.pages.default-settings';

    public array $data = [];

    public function mount(): void
    {
        $formData = [];
        foreach (Sites::getSites() as $site) {
            $formData["chat_enabled_{$site['id']}"] = (bool) Customsetting::get('chat_enabled', $site['id'], false);
            $formData["chat_primary_color_{$site['id']}"] = Customsetting::get('chat_primary_color', $site['id'], '#111827');
            $formData["chat_on_primary_color_{$site['id']}"] = Customsetting::get('chat_on_primary_color', $site['id'], '#ffffff');
            $formData["chat_radius_{$site['id']}"] = Customsetting::get('chat_radius', $site['id'], 16);
            $formData["chat_position_{$site['id']}"] = Customsetting::get('chat_position', $site['id'], 'right');
            $formData["chat_offset_{$site['id']}"] = Customsetting::get('chat_offset', $site['id'], 24);
            $formData["chat_title_{$site['id']}"] = Customsetting::get('chat_title', $site['id'], 'Chat met ons');
            $formData["chat_greeting_{$site['id']}"] = Customsetting::get('chat_greeting', $site['id'], 'Hoi! Waar kan ik je mee helpen?');
            $formData["chat_avatar_url_{$site['id']}"] = Customsetting::get('chat_avatar_url', $site['id'], null);
            $formData["chat_out_of_hours_behavior_{$site['id']}"] = Customsetting::get('chat_out_of_hours_behavior', $site['id'], 'ai_only');
            $formData["chat_delay_notice_{$site['id']}"] = Customsetting::get('chat_delay_notice', $site['id'], 'We zijn nu buiten openingstijden. Je kunt gerust je bericht achterlaten — een reactie kan iets langer duren.');
            $formData["chat_search_driver_{$site['id']}"] = Customsetting::get('chat_search_driver', $site['id'], 'fulltext');
            foreach ([ChatFeatures::RAG_V2, ChatFeatures::ORDER_LOOKUP_V2, ChatFeatures::SAFETY_V2] as $flag) {
                $formData["{$flag}_{$site['id']}"] = (bool) Customsetting::get($flag, $site['id'], false);
            }
            $formData["chat_contact_phone_{$site['id']}"] = Customsetting::get('chat_contact_phone', $site['id']);
            $formData["chat_contact_email_{$site['id']}"] = Customsetting::get('chat_contact_email', $site['id']);
            $formData["chat_handoff_notifications_{$site['id']}"] = (bool) Customsetting::get('chat_handoff_notifications', $site['id'], true);
            $formData["chat_new_message_indicator_{$site['id']}"] = Customsetting::get('chat_new_message_indicator', $site['id'], 'badge');
            $formData["chat_cart_nudge_{$site['id']}"] = (bool) Customsetting::get('chat_cart_nudge', $site['id'], false);
            $formData["chat_cart_nudge_message_{$site['id']}"] = Customsetting::get('chat_cart_nudge_message', $site['id']);
        }

        $this->form->fill($formData);
    }

    public function form(Schema $schema): Schema
    {
        $tabs = [];
        foreach (Sites::getSites() as $site) {
            $tabs[] = Tab::make($site['id'])
                ->label(ucfirst($site['name']))
                ->schema([
                    Toggle::make("chat_enabled_{$site['id']}")
                        ->label(__('Chat ingeschakeld')),
                    ColorPicker::make("chat_primary_color_{$site['id']}")
                        ->label(__('Primaire kleur')),
                    ColorPicker::make("chat_on_primary_color_{$site['id']}")
                        ->label(__('Tekst op primair')),
                    TextInput::make("chat_radius_{$site['id']}")
                        ->label(__('Hoekradius (px)'))
                        ->numeric(),
                    Select::make("chat_position_{$site['id']}")
                        ->label(__('Positie'))
                        ->options(['right' => __('Rechtsonder'), 'left' => __('Linksonder')]),
                    TextInput::make("chat_offset_{$site['id']}")
                        ->label(__('Marge (px)'))
                        ->numeric(),
                    TextInput::make("chat_title_{$site['id']}")
                        ->label(__('Titel')),
                    Textarea::make("chat_greeting_{$site['id']}")
                        ->label(__('Begroeting')),
                    mediaHelper()->field("chat_avatar_url_{$site['id']}", 'Avatar', isImage: true),
                    Select::make("chat_out_of_hours_behavior_{$site['id']}")
                        ->label(__('Buiten openingstijden'))
                        ->options([
                            'ai_only' => __('Alleen AI'),
                            'contact_form' => __('Contactformulier'),
                            'callback' => __('Terugbelverzoek'),
                            'accept_delayed' => __('Chats blijven ontvangen (met melding langere reactietijd)'),
                        ])
                        ->default('ai_only'),
                    Textarea::make("chat_delay_notice_{$site['id']}")
                        ->label(__('Melding buiten openingstijden'))
                        ->helperText(__('Getoond in de chat wanneer er buiten openingstijden toch gechat kan worden ("Chats blijven ontvangen"). Vermeld bijvoorbeeld dat een reactie langer kan duren.'))
                        ->rows(2),
                    Select::make("chat_search_driver_{$site['id']}")
                        ->label(__('Zoekstrategie'))
                        ->options([
                            'fulltext' => __('Zoeken op tekst (LIKE)'),
                            'embedding' => __('Semantisch (embeddings)'),
                        ])
                        ->default('fulltext'),
                    Toggle::make(ChatFeatures::RAG_V2."_{$site['id']}")
                        ->label(__('Chatbot: slimmere kennis (bèta)'))
                        ->helperText(__('Deelt pagina\'s en artikelen op in stukken, geeft de chatbot de passende tekst mee en werkt de index bij zodra je iets opslaat. Werkt het best met de zoekstrategie Semantisch.'))
                        ->default(false),
                    Toggle::make(ChatFeatures::ORDER_LOOKUP_V2."_{$site['id']}")
                        ->label(__('Chatbot: bestelling opzoeken met postcode (bèta)'))
                        ->helperText(__('Een klant kan zijn bestelling ook vinden met ordernummer en postcode. Pogingen worden per bezoeker over alle gesprekken geteld.'))
                        ->default(false),
                    Toggle::make(ChatFeatures::SAFETY_V2."_{$site['id']}")
                        ->label(__('Chatbot: extra beveiliging en plafonds (bèta)'))
                        ->helperText(__('Behandelt websitetekst als data, haalt onbekende e-mailadressen en telefoonnummers uit antwoorden en zet een plafond op het aantal AI-antwoorden. Antwoorden komen dan in één keer in plaats van woord voor woord.'))
                        ->default(false),
                    TextInput::make("chat_contact_phone_{$site['id']}")
                        ->label(__('Snelcontact telefoonnummer'))
                        ->tel()
                        ->helperText(__('Telefoonnummer voor snelcontact in de chat. Leeg = bedrijfsnummer gebruiken.')),
                    TextInput::make("chat_contact_email_{$site['id']}")
                        ->label(__('Snelcontact e-mailadres'))
                        ->email()
                        ->helperText(__('E-mailadres voor snelcontact in de chat. Leeg = standaard site-e-mail gebruiken.')),
                    Toggle::make("chat_handoff_notifications_{$site['id']}")
                        ->label(__('E-mail bij doorverbinden naar medewerker'))
                        ->helperText(__('Ontvang een e-mail wanneer een bezoeker om een medewerker vraagt.'))
                        ->default(true),
                    Select::make("chat_new_message_indicator_{$site['id']}")
                        ->label(__('Melding bij nieuw bericht (chat gesloten)'))
                        ->options([
                            'badge' => __('Groen bolletje met aantal'),
                            'preview' => __('Voorbeeld van het bericht boven het icoon'),
                        ])
                        ->default('badge'),
                    Toggle::make("chat_cart_nudge_{$site['id']}")
                        ->label(__('Proactieve mandje-nudge'))
                        ->helperText(__('Spreek bezoekers met producten in hun mandje proactief aan (max 1x per uur per bezoeker).'))
                        ->default(false),
                    TextInput::make("chat_cart_nudge_message_{$site['id']}")
                        ->label(__('Tekst van de mandje-nudge'))
                        ->placeholder(__('Kan ik je ergens mee helpen met je bestelling? 🛒')),
                ])
                ->columns(['default' => 1, 'lg' => 2]);
        }

        return $schema
            ->schema([Tabs::make('Sites')->tabs($tabs)])
            ->statePath('data');
    }

    public function submit(): void
    {
        foreach (Sites::getSites() as $site) {
            $state = $this->form->getState();
            Customsetting::set('chat_enabled', $state["chat_enabled_{$site['id']}"] ? '1' : '0', $site['id']);
            Customsetting::set('chat_primary_color', $state["chat_primary_color_{$site['id']}"] ?? '#111827', $site['id']);
            Customsetting::set('chat_on_primary_color', $state["chat_on_primary_color_{$site['id']}"] ?? '#ffffff', $site['id']);
            Customsetting::set('chat_radius', (string) ($state["chat_radius_{$site['id']}"] ?? 16), $site['id']);
            Customsetting::set('chat_position', $state["chat_position_{$site['id']}"] ?? 'right', $site['id']);
            Customsetting::set('chat_offset', (string) ($state["chat_offset_{$site['id']}"] ?? 24), $site['id']);
            Customsetting::set('chat_title', $state["chat_title_{$site['id']}"] ?? 'Chat met ons', $site['id']);
            Customsetting::set('chat_greeting', $state["chat_greeting_{$site['id']}"] ?? 'Hoi! Waar kan ik je mee helpen?', $site['id']);
            Customsetting::set('chat_avatar_url', $state["chat_avatar_url_{$site['id']}"] ?? null, $site['id']);
            Customsetting::set('chat_out_of_hours_behavior', $state["chat_out_of_hours_behavior_{$site['id']}"] ?? 'ai_only', $site['id']);
            Customsetting::set('chat_delay_notice', $state["chat_delay_notice_{$site['id']}"] ?? null, $site['id']);
            Customsetting::set('chat_search_driver', $state["chat_search_driver_{$site['id']}"] ?? 'fulltext', $site['id']);
            foreach ([ChatFeatures::RAG_V2, ChatFeatures::ORDER_LOOKUP_V2, ChatFeatures::SAFETY_V2] as $flag) {
                Customsetting::set($flag, ($state["{$flag}_{$site['id']}"] ?? false) ? '1' : '0', $site['id']);
            }
            Customsetting::set('chat_contact_phone', $state["chat_contact_phone_{$site['id']}"] ?? null, $site['id']);
            Customsetting::set('chat_contact_email', $state["chat_contact_email_{$site['id']}"] ?? null, $site['id']);
            Customsetting::set('chat_handoff_notifications', $state["chat_handoff_notifications_{$site['id']}"] ? '1' : '0', $site['id']);
            Customsetting::set('chat_new_message_indicator', $state["chat_new_message_indicator_{$site['id']}"] ?? 'badge', $site['id']);
            Customsetting::set('chat_cart_nudge', $state["chat_cart_nudge_{$site['id']}"] ? '1' : '0', $site['id']);
            Customsetting::set('chat_cart_nudge_message', $state["chat_cart_nudge_message_{$site['id']}"] ?? null, $site['id']);
        }

        Notification::make()
            ->title(__('De chat-instellingen zijn opgeslagen'))
            ->success()
            ->send();

        redirect(ChatSettingsPage::getUrl());
    }
}
