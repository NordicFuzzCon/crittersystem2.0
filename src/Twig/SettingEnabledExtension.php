<?php

namespace App\Twig;

use App\Service\Chat\ConversationService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Exposes setting availability to templates. */
final class SettingEnabledExtension extends AbstractExtension
{
    public function __construct(private readonly ConversationService $chat)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('chat_enabled', fn (): bool => $this->chat->enabled()),
        ];
    }
}
