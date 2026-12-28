<?php

declare(strict_types=1);

namespace App\Lab\ScreensTemplate;

final class ScreensTemplateBrief
{
    public static function get(): array
    {
        return ['slug' => ScreensTemplateRunner::REFERENCE, 'title' => 'Saved screen templates: PHP and Node in the real kit',
            'brief' => 'Fill the same saved fancy-screens template through the selected fancy-template PHP and built Node runtimes. Render both trees through the real Screen registry and kit in one finite headless Chromium session. Check filled text, authored markdown with literal data, identical trees, a missing chart measurement as a gap while its label stays and a real zero stays zero, and refused-field tokens rejected before rendering. Verify selected source and loaded runtime files. No model is called. Saved corpus sha256: '.hash_file('sha256', base_path('lanes/screens-template/saved.json')),
            'structural' => 'Six independent checks recompute verdicts from original trees, refusal errors, raw DOM/SVG positions and browser diagnostics. A missing witness or non-zero exit fails. Candidate credit requires unchanged source, installed modules and original finite receipts.',
            'semantic' => ''];
    }
}
