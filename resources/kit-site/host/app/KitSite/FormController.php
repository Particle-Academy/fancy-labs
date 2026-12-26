<?php

declare(strict_types=1);

namespace App\KitSite;

use FancyCaptcha\Rules\Captcha;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A `kit:Form` submit. Validated against the SAME spec the island rendered
 * from, so a field the browser shows is a field the server checks. A valid
 * submit stores exactly one row; an invalid one stores none.
 */
final class FormController
{
    public function __invoke(Request $request, string $form): RedirectResponse
    {
        $spec = SiteData::form($form);
        abort_if($spec === null, 404);

        $rules = [];
        foreach ((array) $spec['fields'] as $field) {
            $rule = [($field['required'] ?? false) ? 'required' : 'nullable'];
            $rule[] = match ($field['type']) {
                'email' => 'email:rfc',
                'number' => 'numeric',
                'date' => 'date',
                'checkbox' => 'in:1',
                default => 'string',
            };
            if (in_array($field['type'], ['select', 'radio'], true)) {
                $rule[] = 'in:'.implode(',', array_column((array) ($field['options'] ?? []), 'value'));
            }
            if ($field['type'] === 'number' && isset($field['min'])) {
                $rule[] = 'min:'.$field['min'];
            }
            $rule[] = 'max:2000';
            $rules[(string) $field['name']] = $rule;
        }

        if ($spec['captcha'] ?? false) {
            $rules['captcha'] = [new Captcha($form)];
        }

        $data = $request->validate($rules);
        unset($data['captcha']);

        DB::table('submissions')->insert([
            'form' => $form,
            'payload' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return redirect((string) ($spec['success'] ?? url()->previous()));
    }
}
