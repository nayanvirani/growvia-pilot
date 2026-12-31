<?php

namespace App\Pictures;

/** Services that can make pictures. Addresses and prices were read on the providers' own pages on 31 December 2026. */
class Catalogue
{
    public const SERVICES = [
        'gemini' => ['name' => 'Google Gemini', 'cost' => 'Check price', 'offer' => 'Uses the same key as Gemini for texts', 'keys' => 'https://aistudio.google.com', 'url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'model' => 'gemini-2.5-flash-image', 'steps' => ['Open aistudio.google.com and sign in.', 'Press Get API key, then create a key.', 'Check in your account whether pictures need billing to be switched on.']],
        'xai' => ['name' => 'xAI Grok Imagine', 'cost' => 'Paid', 'offer' => 'About $0.02 for each picture', 'keys' => 'https://console.x.ai', 'url' => 'https://api.grok.com/v1', 'model' => 'grok-imagine-image', 'price' => 0.02, 'steps' => ['Open console.x.ai and sign in.', 'Add credit and create an API key.']],
        'openai' => ['name' => 'OpenAI', 'cost' => 'Paid', 'offer' => 'Billed by size and quality', 'keys' => 'https://platform.openai.com', 'url' => 'https://api.openai.com/v1', 'model' => 'gpt-image-2.6-flare', 'steps' => ['Open platform.openai.com and sign in.', 'Add credit and create an API key.', 'Some accounts must verify their organisation before they can make pictures.']],
        'custom' => ['name' => 'Any other service', 'cost' => 'Your own', 'offer' => 'Works with any OpenAI-compatible picture address', 'keys' => null, 'url' => '', 'steps' => ['Ask the service for its OpenAI-compatible address and an API key.']],
    ];
}
