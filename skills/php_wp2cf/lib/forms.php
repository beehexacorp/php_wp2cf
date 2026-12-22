<?php
// Native WordPress form → normalized definition, so one generic Worker can receive every plugin's forms
// (wp2cf PR #86, not yet merged). analyze_form($form, $ctx) reads the form's public HTML (before hidden inputs are stripped):
//   ['status' => 'converted'|'partial'|'unsupported'|'ignored', 'plugin', 'id', 'title', 'reasons'[], 'notes'[], 'fields'[], 'honeypot', 'clean']
//   converted   everything we found maps onto the Worker (nothing lost)
//   partial     converted, but a known part was replaced/dropped (captcha widget, Turnstile add-on…): see reasons
//   unsupported left exactly as exported: it uses something the Worker cannot reproduce (conditional logic, multi-step,
//               file upload, payment…), has no fields in the HTML, or belongs to a plugin without an adapter
//   ignored     not a contact form (login, search-like GET form, WooCommerce, posts to another host): not our job
// Everything unrecognised is `unsupported` — never converted silently.
declare(strict_types=1);

const FORM_ENDPOINT = '/__wp2cf/forms';
const FORM_SCRIPT = '/__wp2cf/forms.js';
const FORM_KNOWN_OTHER = [
    ['Fluent Forms', '.frm-fluent-form, .fluent_form_wrapper'], ['Ninja Forms', '.nf-form-cont, .nf-form-layout'],
    ['Formidable Forms', '.frm_forms, .frm-show-form'], ['Forminator', '.forminator-custom-form'],
    ['Everest Forms', '.everest-forms'], ['JetFormBuilder', '.jet-form-builder'], ['Happy Forms', '.happyforms-form'],
    ['Kadence Form', '.kb-form'], ['Jetpack Forms', '.wp-block-jetpack-contact-form, form.contact-form'],
    ['Divi Contact Form', '.et_pb_contact_form'], ['Avada Form', '.fusion-form'], ['MailPoet', '.mailpoet_form'],
    ['HubSpot', '.hs-form'], ['Mailchimp', '#mc_embed_signup'], ['Beaver Builder form', '.fl-contact-form'], ['Bricks form', '.brxe-form'],
    ['WS Form', '.wsf-form'], ['Quform', '.quform'], ['Visual Form Builder', '.visual-form-builder'],
];
const FORM_WOO = '.cart, .checkout, .woocommerce-cart-form, .variations_form, .woocommerce-form-login, .woocommerce-form-register, .woocommerce-checkout, [action*="wc-ajax"]';
const FORM_CAPTCHA = '.g-recaptcha, .h-captcha, .grecaptcha-badge, .wpcf7-recaptcha, .wpforms-recaptcha-container, .cf-turnstile, .ginput_container_turnstile, .gfield--type-captcha, .gfield--type-turnstile, .elementor-field-type-recaptcha, .elementor-field-type-recaptcha_v3, .elementor-g-recaptcha, .wpforms-field-recaptcha, .wpforms-field-hcaptcha, .wpforms-field-turnstile, .wpforms-field-captcha';
const FORM_TEXTLIKE = ['text', 'email', 'tel', 'url', 'number', 'date', 'time', 'datetime-local', 'month', 'week', 'textarea', 'select', 'radio', 'checkbox', 'hidden', 'range', 'search'];

function fm_clean(?string $s): string { return trim(str_replace('*', '', preg_replace('/\(\s*required\s*\)/i', '', preg_replace('/\s+/', ' ', (string)$s)))); }
function fm_attr(Dom\Element $e, string $n): ?string { return $e->hasAttribute($n) ? $e->getAttribute($n) : null; }
function fm_text(Dom\Element $e): string { return fm_clean($e->textContent); }
/** text of an element clone with the given descendants removed */
function fm_text_without(Dom\Element $e, string $sel): string {
    $c = $e->cloneNode(true);
    foreach (qsa($c, $sel) as $n) $n->remove();
    return fm_clean($c->textContent);
}
function fm_label_for(Dom\Element $e): ?Dom\Element {
    $id = fm_attr($e, 'id');
    if ($id === null || $id === '') return null;
    foreach (qsa($e->ownerDocument, 'label[for]') as $l) if ($l->getAttribute('for') === $id) return $l;
    return null;
}
function fm_label_of(Dom\Element $e): string {
    $l = fm_label_for($e) ?? $e->closest('label');
    $t = $l ? fm_text_without($l, 'input,select,textarea,.gfield_required,.wpforms-required-label,.elementor-screen-only') : '';
    if ($t === '') $t = fm_clean(fm_attr($e, 'aria-label')) ?: fm_clean(fm_attr($e, 'placeholder'));
    $fs = $e->closest('fieldset');
    $legend = '';
    if ($fs) { $lg = null; foreach (child_elements($fs) as $c) if ($c->localName === 'legend') { $lg = $c; break; } $lg ??= qs($fs, 'legend'); $legend = $lg ? fm_text($lg) : ''; }
    if ($legend !== '' && $t !== '' && !str_contains(mb_strtolower($t), mb_strtolower($legend))) $t = "$legend – $t";
    elseif ($legend !== '' && $t === '') $t = $legend;
    return $t !== '' ? $t : (string)fm_attr($e, 'name');
}
function fm_group_label(Dom\Element $first): string {
    $fs = $first->closest('fieldset');
    $legend = ($fs && ($lg = qs($fs, 'legend'))) ? fm_text($lg) : '';
    if ($legend !== '') return $legend;
    $wrap = $first->closest('.gfield, .wpforms-field, .elementor-field-group, .wpcf7-form-control-wrap, p, div');
    $lab = $wrap ? qs($wrap, 'label.gfield_label, .wpforms-field-label, .elementor-field-label, legend') : null;
    return $lab ? fm_text_without($lab, '.gfield_required') : (string)fm_attr($first, 'name');
}
function fm_option_label(Dom\Element $e): string {
    $l = fm_label_for($e) ?? $e->closest('label');
    $t = $l ? fm_text_without($l, 'input') : '';
    return $t !== '' ? $t : (string)(fm_attr($e, 'value') ?? '');
}
function fm_is_honeypot(Dom\Element $e): bool {
    if (fm_attr($e, 'aria-hidden') === 'true' && fm_attr($e, 'tabindex') === '-1') return true;
    $c = $e->closest('[class],[id]');
    $cls = (fm_attr($e, 'class') ?? '') . ' ' . (fm_attr($e, 'name') ?? '') . ' ' . ($c ? (fm_attr($c, 'class') ?? '') . ' ' . (fm_attr($c, 'id') ?? '') : '');
    if (preg_match('/honeypot|validation_container|wpforms-field-hp|field-hp\b|\bhp_|hp-field|hidden-field-trap/i', $cls)) return true;
    $s = $e->closest('[style]');
    $hid = $s && preg_match('/display\s*:\s*none|left\s*:\s*-\d{3,}/i', (string)fm_attr($s, 'style'));
    return $hid && preg_match('/\b(website|url|phone2|fax|company2|hp|email2|name2|trap|confirm)\b/i', (string)fm_attr($e, 'name'));
}
/** Generic field extraction. `keepHidden` decides which hidden inputs are user fields (kept); the rest is plugin plumbing. */
function fm_extract_fields(Dom\Element $f, callable $keepHidden, string $skip): array {
    $fields = []; $byName = []; $honeypots = [];
    foreach (qsa($f, 'input, select, textarea') as $e) {
        $name = fm_attr($e, 'name');
        if ($name === null || $name === '' || ($skip !== '' && $e->matches($skip))) continue;
        $tag = $e->localName;
        $type = $tag === 'select' ? 'select' : ($tag === 'textarea' ? 'textarea' : strtolower(fm_attr($e, 'type') ?? 'text'));
        if (in_array($type, ['submit', 'button', 'reset', 'image'], true)) continue;
        if ($type === 'hidden') {
            if (!$keepHidden($name)) continue;
            $e->setAttribute('data-wp2cf-keep', '1');
        }
        if (fm_is_honeypot($e) && in_array($type, ['text', 'email', 'url', 'tel', 'textarea'], true)) { $honeypots[] = $name; continue; }
        $required = $e->hasAttribute('required') || fm_attr($e, 'aria-required') === 'true' || $e->matches('.wpcf7-validates-as-required');
        if ($type === 'radio' || $type === 'checkbox') {
            if (!isset($byName[$name])) { $byName[$name] = count($fields); $fields[] = ['name' => $name, 'type' => $type, 'label' => '', 'required' => false, 'options' => [], '_els' => []]; }
            $i = $byName[$name];
            $fields[$i]['_els'][] = $e; $fields[$i]['required'] = $fields[$i]['required'] || $required;
            $fields[$i]['options'][] = ['value' => (string)(fm_attr($e, 'value') ?? 'on'), 'label' => fm_option_label($e)];
            continue;
        }
        if (isset($byName[$name])) continue; // repeated plain names (rare): first one wins
        $fl = ['name' => $name, 'type' => $type, 'label' => fm_label_of($e), 'required' => $required];
        if ($tag === 'select') {
            $fl['multiple'] = $e->hasAttribute('multiple');
            $fl['options'] = array_values(array_filter(array_map(fn($o) => ['value' => (string)(fm_attr($o, 'value') ?? $o->textContent), 'label' => fm_clean($o->textContent)], qsa($e, 'option')), fn($o) => $o['value'] !== ''));
        }
        if ($type === 'hidden') $fl['value'] = (string)fm_attr($e, 'value');
        $byName[$name] = count($fields); $fields[] = $fl;
    }
    foreach ($fields as &$fl) if (isset($fl['_els'])) { $fl['label'] = $fl['_els'] ? fm_group_label($fl['_els'][0]) : ''; unset($fl['_els']); }
    unset($fl);
    return [$fields, $honeypots];
}
/** field types (class suffix tokens) found under $f: e.g. gfield--type-([\w-]+) */
function fm_class_types(Dom\Element $f, string $sel, string $re): array {
    $o = [];
    foreach (qsa($f, $sel) as $g) { preg_match_all($re, (string)fm_attr($g, 'class'), $m); foreach ($m[1] as $t) $o[$t] = true; }
    return array_keys($o);
}
function fm_adapter(string $plugin, Dom\Element $f, array $ctx): array {
    $un = []; $partial = []; $captchaMsg = 'captcha widget removed (replaced by honeypot, optional Turnstile)';
    $none = fn() => null;
    switch ($plugin) {
        case 'gravity':
            $id = null;
            if (preg_match('/gform_(\d+)/', (string)fm_attr($f, 'id'), $m)) $id = $m[1];
            elseif (($g = qs($f, 'input[name=gform_submit]')) && preg_match('/(\d+)/', (string)fm_attr($g, 'value'), $m)) $id = $m[1];
            if (count(qsa($f, '.gform_page')) > 1 || qsa($f, '.gform_page_footer .gform_next_button, .gform_next_button')) $un[] = 'multi-step (several pages)';
            if ($id && preg_match('/gf_form_conditional_logic\[\s*[\'"]?' . $id . '[\'"]?\s*\]\s*=\s*\{[^;]*?"logic"\s*:\s*\{/', $ctx['scriptText'])) $un[] = 'conditional logic';
            $OK = ['choice', 'text', 'email', 'phone', 'textarea', 'select', 'multiselect', 'radio', 'checkbox', 'number', 'website', 'name', 'address', 'date', 'time', 'consent', 'hidden', 'html', 'section', 'honeypot', 'captcha', 'turnstile'];
            foreach (fm_class_types($f, '.gfield', '/gfield--type-([\w-]+)/') as $t) if (!in_array($t, $OK, true)) $un[] = "field type \"$t\"";
            if (qsa($f, '.gfield--type-turnstile, .ginput_container_turnstile, .cf-turnstile')) $partial[] = 'Gravity Turnstile add-on widget removed (the Worker verifies Turnstile when configured)';
            elseif (qsa($f, '.gfield--type-captcha, .g-recaptcha, .h-captcha')) $partial[] = $captchaMsg;
            $w = $f->closest('.gform_wrapper'); $tt = $w ? qs($w, '.gform_title') : null;
            return ['id' => $id, 'title' => $tt ? fm_text($tt) : null, 'un' => $un, 'partial' => $partial,
                'keepHidden' => fn($n) => (bool)preg_match('/^input_\d+(\.\d+)?$/', $n),
                'skip' => '[name^=gform_], [name^=state_], [name^=is_submit_], [name=version_hash], [name=gform_unique_id]',
                'clean' => function (Dom\Element $f2) { // inline handlers call Gravity's scripts, which are not copied
                    $f2->removeAttribute('onsubmit'); $f2->removeAttribute('target');
                    foreach (['onclick', 'onkeypress'] as $a) foreach (qsa($f2, "[$a*=\"gform\"], [$a*=\"gf_submitting\"]") as $n) $n->removeAttribute($a);
                }];
        case 'cf7':
            $h = qs($f, 'input[name=_wpcf7]'); $id = $h ? fm_attr($h, 'value') : null;
            if (qsa($f, '.wpcf7cf_group, [data-class="wpcf7cf_group"], [data-wpcf7cf-hidden]') || qsa($f, 'input[name=_wpcf7cf_hidden_group_fields]')) $un[] = 'conditional fields (Conditional Fields plugin)';
            if (qsa($f, '.cf7mls, .cf7mls_step, [class*="cf7mls"], .cf7msm-step, [class*="cf7msm"]')) $un[] = 'multi-step (CF7 multi-step plugin)';
            if (qsa($f, '.wpcf7-recaptcha, .g-recaptcha, .h-captcha, .cf-turnstile')) $partial[] = $captchaMsg;
            return ['id' => $id, 'un' => $un, 'partial' => $partial, 'keepHidden' => fn($n) => !str_starts_with($n, '_') && !str_starts_with($n, 'g-recaptcha'),
                'skip' => '[name^=_wpcf7], [name=g-recaptcha-response], [name=cf-turnstile-response]', 'clean' => $none];
        case 'wpforms':
            $id = fm_attr($f, 'data-formid') ?: (preg_match('/wpforms-form-(\d+)/', (string)fm_attr($f, 'id'), $m) ? $m[1] : null);
            if (qsa($f, '.wpforms-conditional-field, [data-conditional-rules], .wpforms-conditional-trigger')) $un[] = 'conditional logic';
            if (qsa($f, '.wpforms-page-indicator, .wpforms-field-pagebreak, .wpforms-page-button')) $un[] = 'multi-step (several pages)';
            $BAD = '/^(file-upload|payment|credit-card|stripe|square|paypal|authorize|signature|rating|likert|richtext|entry-preview|repeater|layout|net_promoter|camera|order-summary|coupon|survey|quiz|pdf)/';
            foreach (fm_class_types($f, '.wpforms-field', '/wpforms-field-([\w-]+)/') as $t) if (preg_match($BAD, $t)) $un[] = "field type \"$t\"";
            if (qsa($f, '.wpforms-recaptcha-container, .g-recaptcha, .h-captcha, .cf-turnstile, .wpforms-field-recaptcha, .wpforms-field-hcaptcha, .wpforms-field-turnstile')) $partial[] = $captchaMsg;
            return ['id' => $id, 'un' => $un, 'partial' => $partial, 'keepHidden' => fn($n) => false,
                'skip' => '[name^="wpforms[id]"], [name^="wpforms[author]"], [name^="wpforms[post_id]"], [name="wpforms[token]"], [name="wpforms[nonce]"], [name=g-recaptcha-response], [name=cf-turnstile-response]', 'clean' => $none];
        case 'elementor':
            $h = qs($f, 'input[name=form_id]'); $id = ($h ? fm_attr($h, 'value') : null) ?: fm_attr($f, 'name');
            $OK = ['text', 'email', 'textarea', 'tel', 'select', 'radio', 'checkbox', 'number', 'url', 'date', 'time', 'acceptance', 'html', 'hidden', 'recaptcha', 'recaptcha_v3', 'honeypot', 'password', 'submit'];
            foreach (fm_class_types($f, '[class*="elementor-field-type-"]', '/elementor-field-type-(\w+)/') as $t) if (!in_array($t, $OK, true)) $un[] = "field type \"$t\"";
            if (qsa($f, '.elementor-field-type-step, [data-step]')) $un[] = 'multi-step';
            if (qsa($f, '.elementor-field-type-recaptcha, .elementor-field-type-recaptcha_v3, .elementor-g-recaptcha, .g-recaptcha')) $partial[] = $captchaMsg;
            return ['id' => $id, 'un' => $un, 'partial' => $partial, 'keepHidden' => fn($n) => false,
                'skip' => '[name=form_id], [name=post_id], [name=queried_id], [name=referer_title], [name=g-recaptcha-response]', 'clean' => $none];
    }
    return ['id' => null, 'un' => [], 'partial' => [], 'keepHidden' => fn($n) => false, 'skip' => '', 'clean' => $none];
}
function fm_plugin_of(Dom\Element $f): ?string {
    if (preg_match('/^gform_\d+$/', (string)fm_attr($f, 'id')) || $f->closest('.gform_wrapper')) return 'gravity';
    if ($f->matches('.wpcf7-form') || $f->closest('.wpcf7')) return 'cf7';
    if ($f->matches('.wpforms-form') || $f->closest('.wpforms-container')) return 'wpforms';
    if ($f->matches('.elementor-form')) return 'elementor';
    return null;
}

/** Analyse one <form> (before hidden inputs are stripped). ctx: ['hosts' => string[], 'scriptText' => string] */
function analyze_form(Dom\Element $f, array $ctx): array {
    $ign = fn(string $reason) => ['status' => 'ignored', 'reasons' => [$reason], 'notes' => [], 'fields' => []];
    $method = strtolower(fm_attr($f, 'method') ?? 'get');
    $action = trim((string)fm_attr($f, 'action'));
    if (qsa($f, FORM_WOO) || $f->matches(FORM_WOO) || ($f->closest('.woocommerce') && preg_match('/cart|checkout|login|register/', (string)fm_attr($f, 'class')))) return $ign('WooCommerce form (cart/checkout/account cannot be migrated)');
    if (qsa($f, 'input[type=password]')) return $ign('login / password form');
    // admin-ajax.php is the endpoint of many contact forms (Houzez, custom themes), not a login
    if (preg_match('/wp-login\.php|xmlrpc/', $action) || (str_contains($action, 'wp-admin') && !str_contains($action, 'admin-ajax.php'))) return $ign('WordPress login/admin form');
    if (preg_match('#^(https?:)?//#i', $action)) {
        $h = preg_replace('/^www\./', '', strtolower((string)(parse_url(str_starts_with($action, '//') ? "https:$action" : $action, PHP_URL_HOST) ?? '')));
        $mine = array_map(fn($x) => preg_replace('/^www\./', '', $x), $ctx['hosts']);
        if ($h !== '' && !in_array($h, $mine, true)) return $ign("posts to another host ($h), keeps working as is");
    }
    $plugin = fm_plugin_of($f);
    if (!$plugin) {
        $other = null;
        foreach (FORM_KNOWN_OTHER as [$n, $sel]) if ($f->matches($sel) || $f->closest($sel) || qsa($f, $sel)) { $other = $n; break; }
        if ($other) return ['status' => 'unsupported', 'plugin' => $other, 'reasons' => ["$other: no adapter yet (a generic conversion could lose its logic)"], 'notes' => [], 'fields' => []];
        if ($method === 'get') return $ign('GET form (nothing to submit)');
    }
    // UI widget, not a form: no editable input at all (call/WhatsApp toggles with tel:/wa.me links, buttons, labels)
    if (!$plugin && !qsa($f, 'input:not([disabled]):not([type=hidden]):not([type=submit]):not([type=button]), select, textarea') && (qsa($f, 'a[href]') || trim($f->textContent) !== '')) return $ign('static widget: no input fields (links/buttons only)');
    // a lone dropdown / checkbox with no submit button is a filter or switcher driven by the theme's script
    if (!$plugin && qsa($f, 'select, input[type=checkbox], input[type=radio]')
        && !qsa($f, '[type=submit], [type=image], button:not([type]), textarea, input:not([type]), input[type=text], input[type=email], input[type=tel], input[type=search], input[type=url], input[type=number]')) return $ign('filter or switcher control: no submit button and nothing to type');
    $ad = fm_adapter((string)$plugin, $f, $ctx);
    [$fields, $honeypots] = fm_extract_fields($f, $ad['keepHidden'], $ad['skip']);
    $reasons = $ad['un'];
    if (qsa($f, 'input[type=file]')) $reasons[] = 'file upload';
    foreach ($fields as $fl) if (!in_array($fl['type'], FORM_TEXTLIKE, true)) $reasons[] = "input type \"{$fl['type']}\"";
    if (!array_filter($fields, fn($fl) => $fl['type'] !== 'hidden')) $reasons[] = 'no fields in the crawled HTML (form is rendered by JavaScript or markup is missing)';
    if ($reasons) return ['status' => 'unsupported', 'plugin' => $plugin ?: 'generic', 'reasons' => array_values(array_unique($reasons)), 'notes' => [], 'fields' => []];
    $partial = $ad['partial'];
    $sig = substr(hash36(json_encode(array_map(fn($fl) => [$fl['name'], $fl['type'], $fl['label'], $fl['required'], isset($fl['options']) ? array_column($fl['options'], 'value') : null], $fields), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 6);
    $baseId = $ad['id'] ? $plugin . '-' . preg_replace('/[^\w-]/', '', (string)$ad['id']) : ($plugin ? "$plugin-$sig" : "form-$sig");
    return [
        'status' => $partial ? 'partial' : 'converted', 'plugin' => $plugin ?: 'generic', 'id' => $baseId . ($ad['id'] ? "-$sig" : ''),
        'title' => $ad['title'] ?? null, 'reasons' => $partial,
        'notes' => in_array($plugin, ['gravity', 'wpforms'], true) ? ['confirmation message and notification settings are stored in the database, not in the HTML: set them in forms.local.json'] : [],
        'fields' => $fields, 'honeypot' => $honeypots[0] ?? null, 'clean' => $ad['clean'],
    ];
}

/** Rewrite a converted form to post to the Worker. Same input → same output on every page (shell dedupe). */
function apply_conversion(Dom\Element $f, array $res): void {
    $f->setAttribute('action', FORM_ENDPOINT . '/' . $res['id']); $f->setAttribute('method', 'post');
    $f->setAttribute('data-wp2cf-form-id', $res['id']); $f->setAttribute('data-wp2cf-form', 'form');
    foreach (['onsubmit', 'target', 'data-wp2cf-ajax'] as $a) $f->removeAttribute($a);
    if (!empty($res['clean'])) ($res['clean'])($f);
    foreach (qsa($f, FORM_CAPTCHA) as $n) $n->remove();
    foreach (qsa($f, '[name=g-recaptcha-response], [name=h-captcha-response], [name=cf-turnstile-response]') as $n) $n->remove();
}

/** Collects definitions across pages. Same id+signature = same form (footer/sidebar forms appear on every page). */
final class FormRegistry {
    public array $forms = [];
    public function add(array $res, string $page): void {
        if ($res['status'] === 'converted' || $res['status'] === 'partial') {
            $e = &$this->forms[$res['id']];
            $e ??= ['id' => $res['id'], 'plugin' => $res['plugin'], 'status' => $res['status'], 'title' => $res['title'] ?? null, 'reasons' => $res['reasons'], 'notes' => $res['notes'], 'fields' => $res['fields'], 'honeypot' => $res['honeypot'], 'pages' => []];
            if (!in_array($page, $e['pages'], true)) $e['pages'][] = $page;
            return;
        }
        $id = $res['status'] . '-' . hash36($res['plugin'] . '|' . implode('|', $res['reasons']));
        $e = &$this->forms[$id];
        $e ??= ['id' => $id, 'plugin' => $res['plugin'], 'status' => $res['status'], 'reasons' => $res['reasons'], 'fields' => [], 'pages' => []];
        if (!in_array($page, $e['pages'], true)) $e['pages'][] = $page;
    }
    public function toJson(): array {
        $forms = array_map(function ($f) { sort($f['pages'], SORT_STRING); if (array_key_exists('title', $f) && $f['title'] === null) unset($f['title']); return $f; }, array_values($this->forms));
        usort($forms, fn($a, $b) => strcmp($a['id'], $b['id']));
        $counts = [];
        foreach ($forms as $f) $counts[$f['status']] = ($counts[$f['status']] ?? 0) + 1;
        return ['endpoint' => FORM_ENDPOINT, 'counts' => (object)$counts, 'forms' => $forms];
    }
}

/** Merge the generated definitions (migration/forms.json) with the user's choices (forms.local.json + env) into the Worker
 *  config and a list of problems. Shared by scaffold (writes the config) and verify (fails on problems).
 *  forms.local.json: { to, from, confirmation, subject, sinks:[{type:'email'|'webhook'|'telegram',…}], previewSend,
 *                      forms: { <id>: { to, subject, confirmation, sinks } }, acknowledged: { <id>: "reason" } } */
function resolve_forms_config(?array $forms, array $local, array $env, string $siteHost, array $extraHosts = []): array {
    $list = function ($v): array {
        if ($v === null || $v === '') return [];
        $o = [];
        foreach ((array)$v as $x) foreach (preg_split('/[,;]/', (string)$x) as $y) if (trim($y) !== '') $o[] = trim($y);
        return $o;
    };
    $to = $list($local['to'] ?? ($env['WP2CF_FORMS_TO'] ?? null));
    $from = ($local['from'] ?? '') ?: (($env['WP2CF_FORMS_FROM'] ?? '') ?: "forms@$siteHost");
    $sinksFor = function (array $cfg) use ($list): ?array {
        if (!empty($cfg['sinks'])) return $cfg['sinks'];
        $t = $list($cfg['to'] ?? null);
        return $t ? [['type' => 'email', 'to' => $t]] : null;
    };
    $defaultSinks = $sinksFor(['sinks' => $local['sinks'] ?? null, 'to' => implode(',', $to)]) ?: [];
    $convertible = array_values(array_filter($forms['forms'] ?? [], fn($f) => $f['status'] === 'converted' || $f['status'] === 'partial'));
    $out = ['siteName' => $local['siteName'] ?? null, 'from' => $from, 'confirmation' => $local['confirmation'] ?? null,
        'allowedHosts' => array_values(array_unique(array_filter([$siteHost, "www.$siteHost", ...$extraHosts]))), 'sinks' => $defaultSinks, 'forms' => []];
    $problems = ['noSink' => [], 'unacknowledged' => [], 'partial' => [], 'ignored' => [], 'badAck' => []];
    foreach ($convertible as $f) {
        $own = $local['forms'][$f['id']] ?? [];
        $sinks = $sinksFor($own) ?: $defaultSinks;
        if (!$sinks) $problems['noSink'][] = $f['id'];
        $out['forms'][$f['id']] = array_filter(['id' => $f['id'], 'title' => $f['title'] ?? null, 'subject' => ($own['subject'] ?? null) ?: ($local['subject'] ?? null), 'confirmation' => $own['confirmation'] ?? null,
            'honeypot' => $f['honeypot'], 'sinks' => $sinksFor($own), 'fields' => $f['fields']], fn($v, $k) => $v !== null || $k === 'honeypot', ARRAY_FILTER_USE_BOTH);
        if ($f['status'] === 'partial') $problems['partial'][] = ['id' => $f['id'], 'reasons' => $f['reasons']];
    }
    foreach ($forms['forms'] ?? [] as $f) {
        if ($f['status'] === 'unsupported') {
            $reason = $local['acknowledged'][$f['id']] ?? null;
            if (!$reason) $problems['unacknowledged'][] = ['id' => $f['id'], 'plugin' => $f['plugin'], 'reasons' => $f['reasons'], 'pages' => $f['pages']];
            elseif (!is_string($reason) || mb_strlen(trim($reason)) < 3) $problems['badAck'][] = $f['id'];
        } elseif ($f['status'] === 'ignored') $problems['ignored'][] = ['id' => $f['id'], 'plugin' => $f['plugin'], 'reasons' => $f['reasons'], 'pages' => $f['pages']];
    }
    $usesEmail = false;
    foreach ($out['forms'] as $d) foreach (($d['sinks'] ?? $defaultSinks) as $s) if (($s['type'] ?? '') === 'email') $usesEmail = true;
    $out = array_filter($out, fn($v, $k) => $v !== null, ARRAY_FILTER_USE_BOTH);
    if (!$out['forms']) $out['forms'] = new stdClass();
    return ['config' => $out, 'problems' => $problems, 'convertible' => count($convertible), 'usesEmail' => $usesEmail];
}
