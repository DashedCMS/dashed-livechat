<?php

// src/Ai/ToolRegistry.php

namespace Dashed\DashedLivechat\Ai;

use Dashed\DashedLivechat\Models\ChatAgent;
use Dashed\DashedLivechat\Ai\Tools\GetPageTool;
use Dashed\DashedLivechat\Ai\Contracts\ChatTool;
use Dashed\DashedLivechat\Ai\Tools\SearchFaqTool;
use Dashed\DashedLivechat\Ai\Tools\GetProductTool;
use Dashed\DashedLivechat\Ai\Tools\StartReturnTool;
use Dashed\DashedLivechat\Ai\Tools\SearchContentTool;
use Dashed\DashedLivechat\Ai\Tools\GetOrderStatusTool;
use Dashed\DashedLivechat\Ai\Tools\SearchProductsTool;
use Dashed\DashedLivechat\Ai\Tools\GetOpeningHoursTool;
use Dashed\DashedLivechat\Ai\Tools\SaveContactDetailsTool;
use Dashed\DashedLivechat\Ai\Tools\GetStockAndDeliveryTool;
use Dashed\DashedLivechat\Ai\Tools\RequestHumanHandoffTool;
use Dashed\DashedLivechat\Ai\Tools\SubscribeBackInStockTool;

class ToolRegistry
{
    /** @return array<string, class-string<ChatTool>> */
    protected function map(): array
    {
        return [
            'searchProducts' => SearchProductsTool::class,
            'searchContent' => SearchContentTool::class,
            'getProduct' => GetProductTool::class,
            'getPage' => GetPageTool::class,
            'searchFaq' => SearchFaqTool::class,
            'getOrderStatus' => GetOrderStatusTool::class,
            'getOpeningHours' => GetOpeningHoursTool::class,
            'saveContactDetails' => SaveContactDetailsTool::class,
            'requestHumanHandoff' => RequestHumanHandoffTool::class,
            'getStockAndDelivery' => GetStockAndDeliveryTool::class,
            'startReturn' => StartReturnTool::class,
            'subscribeBackInStock' => SubscribeBackInStockTool::class,
        ];
    }

    /** @return ChatTool[] */
    public function forAgent(ChatAgent $agent): array
    {
        $enabled = is_array($agent->enabled_tools) ? $agent->enabled_tools : array_keys($this->map());
        // Contactgegevens opslaan is kernfunctionaliteit; altijd beschikbaar.
        $enabled = array_unique(array_merge($enabled, ['saveContactDetails']));

        return collect($this->map())
            ->only($enabled)
            ->map(fn (string $class) => app($class))
            ->values()
            ->all();
    }

    public function get(string $name): ?ChatTool
    {
        $class = $this->map()[$name] ?? null;

        return $class ? app($class) : null;
    }

    public function toolNames(): array
    {
        return array_keys($this->map());
    }

    public function toolLabels(): array
    {
        return [
            'searchProducts' => 'Producten zoeken',
            'searchContent' => "Pagina's en blogs doorzoeken",
            'getProduct' => 'Productdetails ophalen',
            'getPage' => 'Paginadetails ophalen',
            'searchFaq' => 'Veelgestelde vragen doorzoeken',
            'getOrderStatus' => 'Bestelstatus opvragen (geverifieerd)',
            'getOpeningHours' => 'Openingstijden opvragen',
            'saveContactDetails' => 'Naam/e-mail van bezoeker opslaan',
            'requestHumanHandoff' => 'Doorverbinden met een medewerker',
            'getStockAndDelivery' => 'Voorraad & levertijd opvragen',
            'startReturn' => 'Retour starten',
            'subscribeBackInStock' => 'Terug-op-voorraad-melding instellen',
        ];
    }

    /** @param ChatTool[] $tools */
    public function anthropicSchema(array $tools, ?\Dashed\DashedLivechat\Models\ChatConversation $conversation = null): array
    {
        $orderV2 = $conversation && \Dashed\DashedLivechat\Support\ChatFeatures::orderLookupV2($conversation->site_id);

        return collect($tools)->map(function (ChatTool $t) use ($orderV2) {
            $schema = [
                'name' => $t->name(),
                'description' => $t->description(),
                'input_schema' => $t->inputSchema(),
            ];

            // Bestelling opzoeken v2: de postcode van het afleveradres mag in
            // plaats van het e-mailadres. Het ordernummer blijft verplicht.
            if ($orderV2 && in_array($t->name(), ['getOrderStatus', 'startReturn'], true)) {
                $schema['description'] .= ' In plaats van het e-mailadres mag ook de postcode van het afleveradres. Vraag nooit om beide als een van de twee al gegeven is.';
                $schema['input_schema']['properties']['postcode'] = ['type' => 'string', 'description' => 'De postcode van het afleveradres, als de bezoeker die geeft in plaats van het e-mailadres.'];
                $schema['input_schema']['required'] = array_values(array_diff($schema['input_schema']['required'] ?? [], ['email']));
            }

            return $schema;
        })->all();
    }
}
