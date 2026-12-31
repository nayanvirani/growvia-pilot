<?php

namespace App\Ai;

/**
 * Known AI services. "trains" marks free tiers whose terms allow using the content for training.
 * Free limits were read on the providers' own pages on 31 December 2026 and are only suggestions.
 */
class Catalogue
{
    public const SERVICES = [
        'gemini' => ['name' => 'Google Gemini', 'cost' => 'Free tier', 'offer' => 'Many models are free. Free content may be used for training', 'keys' => 'https://aistudio.google.com', 'url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'trains' => true, 'steps' => ['Open aistudio.google.com and sign in.', 'Press Get API key, then create a key.']],
        'groq' => ['name' => 'Groq', 'cost' => 'Free plan', 'offer' => 'Limits per model, for example 100 requests a day', 'keys' => 'https://console.groq.com', 'url' => 'https://api.groq.com/openai/v1', 'daily' => 100, 'steps' => ['Open console.groq.com and sign in.', 'Open API Keys and create a key.']],
        'openrouter' => ['name' => 'OpenRouter', 'cost' => 'Free models', 'offer' => '50 requests a day, or 1,000 after buying 10 credits', 'keys' => 'https://openrouter.ai', 'url' => 'https://openrouter.ai/api/v1', 'daily' => 50, 'trains' => true, 'steps' => ['Open openrouter.ai and sign in.', 'Open Keys and create a key.', 'Free models have ":free" at the end of their name. Some free models may use content for training.']],
        'cloudflare' => ['name' => 'Cloudflare Workers AI', 'cost' => 'Free daily', 'offer' => '10,000 neurons a day', 'keys' => 'https://dash.cloudflare.com', 'url' => 'https://api.cloudflare.com/client/v4/accounts/YOUR_ACCOUNT_ID/ai/v1', 'steps' => ['Open dash.cloudflare.com and copy your account ID.', 'Create an API token that may use Workers AI.', 'Put your account ID into the address below.']],
        'cohere' => ['name' => 'Cohere', 'cost' => 'Free trial key', 'offer' => '1,000 calls a month. Check its terms for commercial use', 'keys' => 'https://dashboard.cohere.com', 'url' => 'https://api.cohere.ai/compatibility/v1', 'monthly' => 1000, 'steps' => ['Open dashboard.cohere.com and sign in.', 'Open API keys and copy your key.']],
        'cerebras' => ['name' => 'Cerebras', 'cost' => 'Trial credit', 'offer' => '$5 for 30 days, needs a payment method', 'keys' => 'https://cloud.cerebras.ai', 'url' => 'https://api.cerebras.ai/v1', 'steps' => ['Open cloud.cerebras.ai and sign in.', 'Create an API key.']],
        'mistral' => ['name' => 'Mistral', 'cost' => 'Paid', 'offer' => 'Pay as you go. Check for a free plan', 'keys' => 'https://console.mistral.ai', 'url' => 'https://api.mistral.ai/v1', 'steps' => ['Open console.mistral.ai and sign in.', 'Add a payment method and create an API key.']],
        'anthropic' => ['name' => 'Anthropic', 'cost' => 'Paid', 'offer' => 'Pay as you go. Can also search the web for the agent', 'keys' => 'https://platform.claude.com', 'url' => null, 'model' => 'claude-opus-5-6', 'price_in' => 4, 'price_out' => 20, 'steps' => ['Open platform.claude.com and sign in.', 'Add credit and create an API key.', 'The suggested model needs 30-day data retention on your account.']],
        'openai' => ['name' => 'OpenAI', 'cost' => 'Paid', 'offer' => 'Pay as you go', 'keys' => 'https://platform.openai.com', 'url' => 'https://api.openai.com/v1', 'steps' => ['Open platform.openai.com and sign in.', 'Add credit and create an API key.']],
        'deepseek' => ['name' => 'DeepSeek', 'cost' => 'Paid', 'offer' => 'Pay as you go', 'keys' => 'https://platform.deepseek.com', 'url' => 'https://api.deepseek.com/v1', 'steps' => ['Open platform.deepseek.com and sign in.', 'Top up and create an API key.']],
        'xai' => ['name' => 'xAI Grok', 'cost' => 'Paid', 'offer' => 'Pay as you go', 'keys' => 'https://console.x.ai', 'url' => 'https://api.x.ai/v1', 'steps' => ['Open console.x.ai and sign in.', 'Add credit and create an API key.']],
        'together' => ['name' => 'Together AI', 'cost' => 'Paid', 'offer' => 'Many open models', 'keys' => 'https://api.together.ai', 'url' => 'https://api.together.ai/v1', 'steps' => ['Open api.together.ai and sign in.', 'Add credit and copy your API key.']],
        'custom' => ['name' => 'Any other service', 'cost' => 'Your own', 'offer' => 'Works with any OpenAI-compatible address', 'keys' => null, 'url' => '', 'steps' => ['Ask the service for its OpenAI-compatible address and an API key.']],
    ];
}
