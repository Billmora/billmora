<?php

namespace App\Http\Controllers\Admin\Settings\Ticket;

use App\Http\Controllers\Controller;
use App\Traits\AuditsSystem;
use Billmora;
use Illuminate\Http\Request;

class TicketingController extends Controller
{
    use AuditsSystem;

    /**
     * Applies permission-based middleware for accessing ticket ticketing settings
     * 
     * @return void
     */
    public function __construct()
    {
        $this->middleware('permission:settings.ticket.view')->only('index');
        $this->middleware('permission:settings.ticket.update')->only('update');
    }

    /**
     * Display the ticketing settings page.
     *
     * @return \Illuminate\View\View
     */
    public function index()
    {
        return view('admin::settings.ticket.ticketing');
    }

    /**
     * Validate and persist the ticketing configuration settings.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'ticketing_departments' => ['required', 'array'],
            'ticketing_number_increment' => ['required', 'integer', 'min:1'],
            'ticketing_number_padding' => ['required', 'integer', 'min:1'],
            'ticketing_number_format' => [
                'required',
                'string',
                'regex:/^\S+$/',
                'regex:/\{number\}/',
                'regex:/^[^{}]*(\{(number|day|month|year)\}[^{}]*)*$/',
            ],
            'ticketing_allow_client_close' => ['boolean'],
            'ticketing_max_attachment_size' => ['required', 'integer', 'min:1', 'max:100'],
            'ticketing_allowed_attachment_types' => [
                'required',
                'string',
                'regex:/^[a-zA-Z0-9]+(,[a-zA-Z0-9]+)*$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    $blocked = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'svg', 'html', 'htm', 'js', 'mjs', 'sh', 'exe', 'bat', 'cmd', 'htaccess', 'env'];
                    $extensions = array_map(fn ($ext) => strtolower(trim($ext)), explode(',', (string) $value));
                    $disallowed = array_values(array_intersect($extensions, $blocked));

                    if (!empty($disallowed)) {
                        $fail('Disallowed attachment extension(s): ' . implode(', ', $disallowed) . '.');
                    }
                },
            ],
        ]);

        $this->updateSettings('ticket', $validated);

        Billmora::setTicket($validated);

        return redirect()->back()->with('success', __('common.save_success', ['attribute' => __('admin/settings/ticket.title')]));
    }
}
