@php
  $tabUrl = fn (array $args = []) => add_query_arg(array_filter(['page' => 'snapshot-system', 'tab' => 'mail'] + $args), admin_url('admin.php'));
  $pageUrl = fn (int $paged) => $tabUrl(['status' => $filters['status'], 's' => $filters['search'], 'paged' => $paged > 1 ? $paged : null]);
  $statusPill = ['sent' => 'is-ok', 'failed' => 'is-critical', 'simulated' => 'is-quiet'];
  $via = ['brevo' => 'Brevo', 'server' => __('Server', 'snapshot-core'), 'fallback' => __('Server, after Brevo failed', 'snapshot-core'), 'simulate' => __('Not sent', 'snapshot-core')];
  $healthy = $transport !== 'brevo' || $keySet;
@endphp

@if ($entry)
  <section class="snap-panel">
    <div class="snap-panel-head">
      <h2>{{ $entry->subject !== '' ? $entry->subject : __('(no subject)', 'snapshot-core') }}</h2>
      <a class="button" href="{!! esc_url($tabUrl()) !!}">{{ __('Back to the log', 'snapshot-core') }}</a>
    </div>

    <dl class="snap-system-facts">
      <dt>{{ __('Result', 'snapshot-core') }}</dt>
      <dd><span class="snap-pill {{ $statusPill[$entry->status] ?? '' }}">{{ __($statuses[$entry->status] ?? $entry->status, 'snapshot-core') }}</span></dd>
      <dt>{{ __('Sent through', 'snapshot-core') }}</dt>
      <dd>{{ $via[$entry->transport] ?? $entry->transport }}</dd>
      <dt>{{ __('When', 'snapshot-core') }}</dt>
      <dd>{{ wp_date(get_option('date_format').' '.get_option('time_format'), strtotime($entry->created_at.' UTC')) }}</dd>
      <dt>{{ __('To', 'snapshot-core') }}</dt>
      <dd>{{ $entry->recipients }}</dd>
      <dt>{{ __('From', 'snapshot-core') }}</dt>
      <dd>{{ $entry->sender }}</dd>
      @if ($entry->message_id !== '')
        <dt>{{ __('Brevo message id', 'snapshot-core') }}</dt>
        <dd><code>{{ $entry->message_id }}</code></dd>
      @endif
      @if ($entry->attachments)
        <dt>{{ __('Attachments', 'snapshot-core') }}</dt>
        <dd>{{ implode(', ', (array) json_decode($entry->attachments, true)) }}</dd>
      @endif
      @if ((int) $entry->resent_of)
        <dt>{{ __('Resend of', 'snapshot-core') }}</dt>
        <dd><a href="{!! esc_url($tabUrl(['entry' => (int) $entry->resent_of])) !!}">#{{ (int) $entry->resent_of }}</a></dd>
      @endif
      @if ($entry->error)
        <dt>{{ __('Error', 'snapshot-core') }}</dt>
        <dd>{{ $entry->error }}</dd>
      @endif
    </dl>

    @if ((int) $entry->private)
      <p class="snap-note">{{ __('This email holds a sign in code or a private link, so its message was not stored and it cannot be resent.', 'snapshot-core') }}</p>
    @elseif ($entry->body === null)
      <p class="snap-note">{{ __('The message was not stored, because Keep the message was off when it was sent.', 'snapshot-core') }}</p>
    @else
      <h3>{{ __('Headers', 'snapshot-core') }}</h3>
      <pre class="snap-system-log" tabindex="0">{{ $entry->headers }}</pre>
      <h3>{{ __('Message', 'snapshot-core') }}</h3>
      @if (stripos((string) $entry->headers, 'text/html') !== false)
        <iframe class="snap-mail-preview" sandbox="" referrerpolicy="no-referrer" title="{{ __('Message preview', 'snapshot-core') }}" srcdoc="{{ $entry->body }}"></iframe>
      @else
        <pre class="snap-system-log" tabindex="0">{{ $entry->body }}</pre>
      @endif
    @endif

    <div class="snap-form-foot">
      @if (! (int) $entry->private && $entry->body !== null)
        <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}">
          {!! $resendNonce !!}
          <input type="hidden" name="action" value="snapshot_mail_resend">
          <input type="hidden" name="entry" value="{{ (int) $entry->id }}">
          <button type="submit" class="button button-primary">{{ __('Resend', 'snapshot-core') }}</button>
        </form>
      @endif
      <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}">
        {!! $deleteNonce !!}
        <input type="hidden" name="action" value="snapshot_mail_delete">
        <input type="hidden" name="entry" value="{{ (int) $entry->id }}">
        <button type="submit" class="button">{{ __('Delete entry', 'snapshot-core') }}</button>
      </form>
    </div>
  </section>
@else
  <div class="snap-grid">
    <section class="snap-panel">
      <div class="snap-panel-head">
        <h2>{{ __('Email delivery', 'snapshot-core') }}</h2>
        <span class="snap-pill {{ $healthy ? ($transport === 'simulate' ? 'is-warning' : 'is-ok') : 'is-critical' }}">{{ __($transports[$transport] ?? $transport, 'snapshot-core') }}</span>
      </div>

      <dl class="snap-system-facts">
        <dt>{{ __('Sends from', 'snapshot-core') }}</dt>
        <dd>{{ $from }}</dd>
        <dt>{{ __('Brevo API key', 'snapshot-core') }}</dt>
        <dd>{{ $keyUnreadable ? __('Saved, but it cannot be read since the site keys changed. Enter it again.', 'snapshot-core') : ($keySet ? ($keyLocked ? __('Set in wp-config.php', 'snapshot-core') : __('Saved, encrypted', 'snapshot-core')) : __('Not set', 'snapshot-core')) }}</dd>
        @if ($connection)
          <dt>{{ __('Brevo account', 'snapshot-core') }}</dt>
          <dd>
            @if ($connection['ok'])
              {{ $connection['email'] }}@if ($connection['company'] !== '') ({{ $connection['company'] }})@endif
              @if ($connection['credits'] !== '')<br><span class="snap-muted">{{ sprintf(__('Credits: %s', 'snapshot-core'), $connection['credits']) }}</span>@endif
            @else
              {{ $connection['error'] }}
            @endif
            <br><span class="snap-muted">{{ sprintf(__('Checked %s ago', 'snapshot-core'), human_time_diff((int) $connection['checked'])) }}</span>
          </dd>
          @if ($connection['ok'] && ! empty($connection['senders']))
            <dt>{{ __('Brevo senders', 'snapshot-core') }}</dt>
            <dd>{{ implode(', ', array_column($connection['senders'], 'email')) }}</dd>
          @endif
        @endif
        <dt>{{ __('Failure alerts', 'snapshot-core') }}</dt>
        <dd>
          @if (! $alertsOn)
            {{ __('Off', 'snapshot-core') }}
          @else
            {{ $alertRecipients !== [] ? implode(', ', $alertRecipients) : __('No email recipient', 'snapshot-core') }}@if (in_array('webhook', $alertChannels, true)), {{ __('and the chat webhook', 'snapshot-core') }}@endif
          @endif
        </dd>
        <dt>{{ __('Last 7 days', 'snapshot-core') }}</dt>
        <dd>{{ sprintf(__('%1$s sent, %2$s failed, %3$s not sent (simulated)', 'snapshot-core'), number_format_i18n($week['sent'] ?? 0), number_format_i18n($week['failed'] ?? 0), number_format_i18n($week['simulated'] ?? 0)) }}</dd>
        @if ($lastFailed)
          <dt>{{ __('Last failure', 'snapshot-core') }}</dt>
          <dd><a href="{!! esc_url($tabUrl(['entry' => (int) $lastFailed->id])) !!}">{{ sprintf(__('%s ago', 'snapshot-core'), human_time_diff(strtotime($lastFailed->created_at.' UTC'))) }}</a>: {{ wp_html_excerpt((string) $lastFailed->error, 140, '…') }}</dd>
        @endif
      </dl>

      @if ($transport === 'brevo' && ! $keySet)
        <p class="snap-note">{!! wp_kses_post(sprintf(__('Brevo is chosen but no API key is set. Paste it in <a href="%s">Delivery</a> below. Brevo checks it as you save.', 'snapshot-core'), esc_url($tabUrl(['section' => 'delivery']).'#snap-seo-brevo_key'))) !!}</p>
      @endif

      @if ($senderVerified === false)
        <p class="snap-note">{{ __('The From address is not in your Brevo senders. Brevo refuses it unless its whole domain is authenticated there.', 'snapshot-core') }}</p>
      @endif

      <div class="snap-form-foot">
        <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}">
          {!! $checkNonce !!}
          <input type="hidden" name="action" value="snapshot_mail_check">
          <button type="submit" class="button" @disabled(! $keySet)>{{ __('Check the Brevo key again', 'snapshot-core') }}</button>
        </form>
        @if ($alertsOn)
          <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}">
            {!! $alertNonce !!}
            <input type="hidden" name="action" value="snapshot_mail_alert_test">
            <button type="submit" class="button">{{ __('Send a test alert', 'snapshot-core') }}</button>
          </form>
        @endif
      </div>
    </section>

    <div class="snap-system-side">
      <section class="snap-panel">
        <div class="snap-panel-head">
          <h2>{{ __('Send a test email', 'snapshot-core') }}</h2>
        </div>
        <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}" class="snap-filters">
          {!! $testNonce !!}
          <input type="hidden" name="action" value="snapshot_mail_test">
          <label>
            <span>{{ __('Send to', 'snapshot-core') }}</span>
            <input type="email" name="to" value="{{ $me }}" required>
          </label>
          <label class="snap-inline"><input type="checkbox" name="html" value="1" checked> {{ __('HTML message', 'snapshot-core') }}</label>
          <button type="submit" class="button button-primary">{{ __('Send test', 'snapshot-core') }}</button>
        </form>
      </section>
    </div>
  </div>

  <div class="snap-settings">
    <nav class="snap-settings-nav" aria-label="{{ __('Email settings sections', 'snapshot-core') }}">
      <ul>
        @foreach ($sections as $key => $item)
          <li>
            <a @class(['is-active' => $key === $section]) href="{!! esc_url($tabUrl(['section' => $key])) !!}" @if ($key === $section) aria-current="page" @endif>{{ __($item['label'], 'snapshot-core') }}</a>
          </li>
        @endforeach
      </ul>
    </nav>

    <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}" class="snap-panel snap-settings-form" autocomplete="off">
      {!! $saveNonce !!}
      <input type="hidden" name="action" value="snapshot_mail_save">
      <input type="hidden" name="section" value="{{ $section }}">

      <h2>{{ __($sections[$section]['label'], 'snapshot-core') }}</h2>
      <p class="snap-note">{{ __($sections[$section]['intro'], 'snapshot-core') }}</p>

      <div class="snap-fields">
        @foreach ($fields as $field)
          @include('snapshot::seo.admin.field', ['field' => $field, 'prefix' => 'snapshot_mail'])
        @endforeach
      </div>

      <div class="snap-form-foot">
        <button type="submit" class="button button-primary">{{ __('Save changes', 'snapshot-core') }}</button>
      </div>
    </form>
  </div>

  <section class="snap-panel">
    <div class="snap-panel-head">
      <h2>{{ __('Email log', 'snapshot-core') }}</h2>
      <span class="snap-muted">
        @if ($logging)
          {{ sprintf(_n('%s email', '%s emails', $total, 'snapshot-core'), number_format_i18n($total)) }} · {{ sprintf(__('Kept for %d days', 'snapshot-core'), $retention) }}
        @else
          {{ __('Off: nothing new is recorded', 'snapshot-core') }}
        @endif
      </span>
    </div>

    @if (! $ready)
      <div class="notice notice-warning inline"><p>{{ __('The email log table is missing. Run wp snap mail install, or check that the database user can create tables.', 'snapshot-core') }}</p></div>
    @else
      <form method="get" action="{!! esc_url(admin_url('admin.php')) !!}" class="snap-filters">
        <input type="hidden" name="page" value="snapshot-system">
        <input type="hidden" name="tab" value="mail">
        <label>
          <span>{{ __('Result', 'snapshot-core') }}</span>
          <select name="status">
            <option value="">{{ __('Any', 'snapshot-core') }}</option>
            @foreach ($statuses as $key => $label)
              <option value="{{ $key }}" @selected($filters['status'] === $key)>{{ __($label, 'snapshot-core') }}</option>
            @endforeach
          </select>
        </label>
        <label>
          <span>{{ __('Search', 'snapshot-core') }}</span>
          <input type="search" name="s" value="{{ $filters['search'] }}" placeholder="{{ __('Recipient, subject or error', 'snapshot-core') }}">
        </label>
        <button type="submit" class="button">{{ __('Filter', 'snapshot-core') }}</button>
      </form>

      @if ($rows === [])
        <p class="snap-empty"><span class="dashicons dashicons-info" aria-hidden="true"></span> {{ __('No emails match.', 'snapshot-core') }}</p>
      @else
        <table class="widefat striped snap-activity-table">
          <thead>
            <tr>
              <th scope="col">{{ __('When', 'snapshot-core') }}</th>
              <th scope="col">{{ __('Result', 'snapshot-core') }}</th>
              <th scope="col">{{ __('To', 'snapshot-core') }}</th>
              <th scope="col">{{ __('Subject', 'snapshot-core') }}</th>
              <th scope="col">{{ __('Through', 'snapshot-core') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($rows as $row)
              @php($time = strtotime($row->created_at.' UTC'))
              <tr>
                <td><time datetime="{{ gmdate('c', $time) }}">{{ wp_date(get_option('date_format').' '.get_option('time_format'), $time) }}</time><br><span class="snap-muted">{{ sprintf(__('%s ago', 'snapshot-core'), human_time_diff($time)) }}</span></td>
                <td><span class="snap-pill {{ $statusPill[$row->status] ?? '' }}">{{ __($statuses[$row->status] ?? $row->status, 'snapshot-core') }}</span></td>
                <td>{{ wp_html_excerpt((string) $row->recipients, 80, '…') }}</td>
                <td>
                  <a href="{!! esc_url($tabUrl(['entry' => (int) $row->id])) !!}">{{ $row->subject !== '' ? $row->subject : __('(no subject)', 'snapshot-core') }}</a>
                  @if ($row->error)
                    <br><span class="snap-muted">{{ wp_html_excerpt((string) $row->error, 140, '…') }}</span>
                  @endif
                </td>
                <td>{{ $via[$row->transport] ?? $row->transport }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      @endif

      <div class="snap-form-foot">
        @if ($total > 0)
          <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}">
            {!! $exportNonce !!}
            <input type="hidden" name="action" value="snapshot_mail_export">
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
            <input type="hidden" name="s" value="{{ $filters['search'] }}">
            <button type="submit" class="button">{{ __('Download as CSV', 'snapshot-core') }}</button>
          </form>
          <form method="post" action="{!! esc_url(admin_url('admin-post.php')) !!}" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('Delete every entry in the email log?', 'snapshot-core') }}">
            {!! $clearNonce !!}
            <input type="hidden" name="action" value="snapshot_mail_clear">
            <button type="submit" class="button">{{ __('Clear the log', 'snapshot-core') }}</button>
          </form>
        @endif
        @if ($pages > 1)
          <nav class="snap-pager" aria-label="{{ __('Email log pages', 'snapshot-core') }}">
            @if ($page > 1)
              <a class="button" href="{!! esc_url($pageUrl($page - 1)) !!}">{{ __('Newer', 'snapshot-core') }}</a>
            @endif
            <span>{{ sprintf(__('Page %1$d of %2$d', 'snapshot-core'), $page, $pages) }}</span>
            @if ($page < $pages)
              <a class="button" href="{!! esc_url($pageUrl($page + 1)) !!}">{{ __('Older', 'snapshot-core') }}</a>
            @endif
          </nav>
        @endif
      </div>
    @endif
  </section>
@endif
