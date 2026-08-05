<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The prompt-library categories + their example prompts, shown as the
 * "Explore what Raya can do" poster and the Prompt Library modal on the Chat
 * page. Kept here so every surface shares one source of truth.
 *
 * Shape: [{ key, label, icon, prompts: [{ title, prompt }] }]
 *   - `title`  the short bold label shown on the tile
 *   - `prompt` the question sent to the agent when the tile is clicked
 *   - `icon`   a lucide-vue-next icon name rendered beside the category
 */
final class AgentCapabilities
{
    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        return [
            [
                'key' => 'diagnostics',
                'label' => 'Diagnostics',
                'icon' => 'Gauge',
                'prompts' => [
                    ['title' => 'Spot key issues', 'prompt' => 'What is hurting performance right now?'],
                    ['title' => 'Conversion blockers', 'prompt' => 'What is stopping more conversions?'],
                    ['title' => 'Fatigue check', 'prompt' => 'Are any ads showing clear signs of fatigue?'],
                    ['title' => 'Next experiments', 'prompt' => 'What should I test next?'],
                    ['title' => 'Analyse this report', 'prompt' => 'Can you break this report down clearly?'],
                    ['title' => 'Creative weaknesses', 'prompt' => 'Why are my weaker creatives underperforming?'],
                    ['title' => 'Kill / scale / hold', 'prompt' => 'Which ads should I kill, scale, or hold?'],
                    ['title' => 'Landing page mismatch', 'prompt' => 'Where do landing pages let strong ads down?'],
                    ['title' => 'Creative diversity audit', 'prompt' => 'Where are the gaps in my creative mix?'],
                ],
            ],
            [
                'key' => 'patterns',
                'label' => 'Patterns',
                'icon' => 'Lightbulb',
                'prompts' => [
                    ['title' => 'White space', 'prompt' => 'What have we not explored enough?'],
                    ['title' => 'Identify trends', 'prompt' => 'Identify key performance trends over time.'],
                    ['title' => 'Hook analysis', 'prompt' => 'Which openings work best?'],
                    ['title' => 'Visual patterns', 'prompt' => 'Which visual traits seem to work?'],
                    ['title' => 'Message patterns', 'prompt' => 'Which messages resonate most?'],
                    ['title' => 'CTA patterns', 'prompt' => 'Which calls to action perform best?'],
                    ['title' => 'Get deeper insights', 'prompt' => 'What deeper insights should I focus on?'],
                    ['title' => 'Format comparison', 'prompt' => 'Which ad formats are working best?'],
                    ['title' => 'Winning patterns', 'prompt' => "What's working and what am I leaning on too hard?"],
                ],
            ],
            [
                'key' => 'audience',
                'label' => 'Audience',
                'icon' => 'Users',
                'prompts' => [
                    ['title' => 'Customer sentiment', 'prompt' => 'What are customers saying about us right now?'],
                    ['title' => 'Voice-of-customer gap', 'prompt' => 'What customer themes are my ads missing?'],
                    ['title' => 'Copy golden nuggets', 'prompt' => 'Which customer quotes could we lift into ads?'],
                    ['title' => 'White-space themes', 'prompt' => 'What untapped customer needs should we claim first?'],
                    ['title' => 'Buying triggers', 'prompt' => 'What pushes customers to start shopping?'],
                    ['title' => 'Source-specific pull', 'prompt' => 'What do customers say on Reddit, X, and Trustpilot?'],
                ],
            ],
            [
                'key' => 'competitors',
                'label' => 'Competitors',
                'icon' => 'Pentagon',
                'prompts' => [
                    ['title' => 'Marketing gap analysis', 'prompt' => 'Where are competitors out-positioning us?'],
                    ['title' => 'Competitor benchmarks', 'prompt' => 'How do we compare against competitors?'],
                    ['title' => 'Angle white space', 'prompt' => 'What competitor angles are we missing?'],
                    ['title' => 'Message differentiation', 'prompt' => 'How can we sound more distinct?'],
                    ['title' => 'Offer comparison', 'prompt' => 'How does our offer stack up?'],
                    ['title' => 'Creative intelligence', 'prompt' => 'What competitor creative patterns stand out?'],
                    ['title' => 'Competitor sentiment', 'prompt' => 'What do customers say about competitors?'],
                ],
            ],
            [
                'key' => 'creative',
                'label' => 'Creative',
                'icon' => 'Palette',
                'prompts' => [
                    ['title' => 'Image spinouts', 'prompt' => 'Create more versions of top image ads.'],
                    ['title' => 'Script variations', 'prompt' => 'Generate fresh versions of winning video ads.'],
                    ['title' => 'Refresh top copy', 'prompt' => 'Refresh winning copy while keeping core drivers.'],
                    ['title' => 'Fix poor ads', 'prompt' => 'Improve weak ads with stronger alternatives.'],
                    ['title' => 'Stronger hooks', 'prompt' => 'Make openings more compelling.'],
                    ['title' => 'CTA upgrade', 'prompt' => 'Strengthen the close and CTA.'],
                    ['title' => 'Product scripts', 'prompt' => 'Draft launch scripts for a new product.'],
                    ['title' => 'More angles', 'prompt' => 'What other messaging directions can I test?'],
                    ['title' => 'Angle variations', 'prompt' => 'Give me more angles.'],
                    ['title' => 'Tone shift', 'prompt' => 'Rewrite top ads in new tones.'],
                    ['title' => 'Audience reframe', 'prompt' => 'Adapt best ads for a new audience segment.'],
                    ['title' => 'VoC-grounded angles', 'prompt' => 'Generate angles from real customer language.'],
                ],
            ],
            [
                'key' => 'inspiration',
                'label' => 'Inspiration',
                'icon' => 'Compass',
                'prompts' => [
                    ['title' => 'Trending in my category', 'prompt' => "What's trending in my category right now?"],
                    ['title' => 'Long-running references', 'prompt' => 'Which ads have proved themselves?'],
                    ['title' => 'Winner lookalikes', 'prompt' => 'Which inspo ads look like my winners?'],
                    ['title' => 'Adjacent-category inspiration', 'prompt' => 'What can I borrow from adjacent categories?'],
                    ['title' => 'Trending hooks', 'prompt' => 'Which TikTok hooks are catching on?'],
                ],
            ],
        ];
    }
}
