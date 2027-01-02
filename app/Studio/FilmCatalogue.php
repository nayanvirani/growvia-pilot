<?php

namespace App\Studio;

/** Services that can make short films. Addresses and prices were read on the providers' own pages on 2 January 2027. */
class FilmCatalogue
{
    public const SERVICES = [
        'gemini' => ['name' => 'Google Gemini Omni', 'cost' => 'Paid', 'offer' => 'About $0.07 for each second. Not part of the free tier', 'keys' => 'https://aistudio.google.com', 'url' => 'https://generativelanguage.googleapis.com/v1beta', 'model' => 'gemini-omni-1.2-flash', 'price' => 0.07, 'steps' => ['Open aistudio.google.com and sign in.', 'Press Get API key, then create a key. The key you use for texts works too.', 'Switch billing on for its project. Films are not free.']],
        'xai' => ['name' => 'xAI Grok Imagine', 'cost' => 'Paid', 'offer' => 'About $0.08 for each second. A simpler model costs $0.02', 'keys' => 'https://console.x.ai', 'url' => 'https://api.grok.com/v1', 'model' => 'grok-imagine-video-1.5', 'price' => 0.08, 'steps' => ['Open console.x.ai and sign in.', 'Add credit and create an API key.', 'For the lowest price, enter grok-imagine-video-1.5-lite as the model and 0.02 as the price.']],
    ];
}
