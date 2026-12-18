<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

class ProposalLocalizationTest extends TestCase
{
    public function test_all_explicit_proposal_translation_keys_are_defined(): void
    {
        $files = [
            resource_path('js/Pages/VAPProposals/Index.vue'),
            resource_path('js/Pages/VAPProposals/Create.vue'),
            resource_path('js/Pages/VAPProposals/Edit.vue'),
            resource_path('js/Components/documents/ProposalEditor.vue'),
            resource_path('js/Components/documents/DocumentPreview.vue'),
            resource_path('js/Pages/VAPProposals/Show.vue'),
            resource_path('js/Pages/VAPProposalTemplates/Index.vue'),
            resource_path('js/Pages/VAPProposalTemplates/Create.vue'),
            resource_path('js/Pages/VAPProposalTemplates/Edit.vue'),
            resource_path('js/Pages/VAPProposalTemplates/Show.vue'),
            resource_path('js/Components/proposal-template/studio-workbench.vue'),
        ];

        $missingKeys = [];

        foreach ($files as $file) {
            $source = file_get_contents($file);

            preg_match_all('/(?:\\$t|trans)\(\s*[\'\"](gestlab\.[^\'\"]+)[\'\"]/', $source, $matches);

            foreach (array_unique($matches[1]) as $key) {
                if (! str_ends_with($key, '.') && ! Lang::has($key, 'pt')) {
                    $missingKeys[] = sprintf('%s: %s', basename($file), $key);
                }
            }
        }

        $this->assertSame([], $missingKeys, "Missing Portuguese proposal translations:\n".implode("\n", $missingKeys));
    }

    public function test_template_library_actions_and_filters_have_portuguese_and_english_labels(): void
    {
        $source = file_get_contents(resource_path('js/Pages/VAPProposalTemplates/Index.vue'));
        preg_match_all("/\\btext\\('([a-z_.]*[a-z_])'/", $source, $matches);
        $this->assertNotEmpty($matches[1]);
        $details = file_get_contents(resource_path('js/Pages/VAPProposalTemplates/Show.vue'));
        preg_match_all("/\\blabel\\('([a-z_]+)'/", $details, $detailsMatches);
        $this->assertNotEmpty($detailsMatches[1]);
        $keys = ['show.cannot_delete', 'show.show_raw', 'show.hide_raw', 'show.activate', 'show.deactivate', 'show.pending', 'show.rejected', 'show.accepted',
            'list.summary', 'stats.accepted', 'stats.used', 'stats.active', 'stats.inactive', 'active', 'inactive',
            'filters.all', 'filters.active', 'filters.inactive', 'import.busy', 'import.process', 'quick_actions.report', 'list.title'];
        foreach (['pt', 'en'] as $locale) {
            foreach (array_unique([...$matches[1], ...$keys, ...array_map(fn (string $key): string => 'show.'.$key, $detailsMatches[1])]) as $key) {
                $path = 'gestlab.general.labels.vap_proposal_templates.'.$key;
                $this->assertTrue(Lang::hasForLocale($path, $locale), "{$locale} {$path}");
            }
        }
    }

    public function test_proposal_editor_copy_is_available_in_portuguese_and_english(): void
    {
        $source = file_get_contents(resource_path('js/Components/documents/ProposalEditor.vue'));
        preg_match_all("/\btext\('([a-z_]+)'\)/", $source, $matches);

        $this->assertNotEmpty($matches[1]);
        $keys = array_unique([...$matches[1], 'discount', 'tax', 'subtotal', 'submit_edit', 'submit_new', 'matrix', 'parameter']);
        foreach (['pt', 'en'] as $locale) {
            foreach ($keys as $key) {
                $path = "gestlab.general.labels.vap_proposals.editor.{$key}";
                $this->assertTrue(Lang::hasForLocale($path, $locale), "{$locale} {$path}");
            }
        }
    }
}
