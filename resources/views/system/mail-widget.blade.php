@php
  $statusIcon = ['ok' => 'yes-alt', 'warning' => 'warning', 'critical' => 'dismiss'];
  $headline = match (true) {
    $transport === 'brevo' && ! $hasKey => __('Brevo has no API key', 'snapshot-core'),
    $transport === 'brevo' && $connection && ! $connection['ok'] => __('Brevo refused the API key', 'snapshot-core'),
    ($day['failed'] ?? 0) > 0 => sprintf(_n('%d email failed today', '%d emails failed today', $day['failed'], 'snapshot-core'), $day['failed']),
    $transport === 'simulate' => __('Email is switched off: nothing is sent', 'snapshot-core'),
    $transport === 'default' => __('Sending through the server', 'snapshot-core'),
    default => __('Email is working', 'snapshot-core'),
  };
@endphp

<div class="snap-widget">
  <div class="snap-status is-{{ $level }}">
    <span class="dashicons dashicons-{{ $statusIcon[$level] }}" aria-hidden="true"></span>
    <span>
      <strong>{{ $headline }}</strong>
      <span class="snap-status-detail">{{ __($transports[$transport] ?? $transport, 'snapshot-core') }}</span>
    </span>
  </div>

  @if ($ready)
    <dl class="snap-widget-stats">
      <div>
        <dt>{{ __('Sent, 24h', 'snapshot-core') }}</dt>
        <dd>{{ number_format_i18n($day['sent'] ?? 0) }}</dd>
      </div>
      <div>
        <dt>{{ __('Failed, 24h', 'snapshot-core') }}</dt>
        <dd>{{ number_format_i18n($day['failed'] ?? 0) }}</dd>
      </div>
      <div>
        <dt>{{ __('Sent, 7 days', 'snapshot-core') }}</dt>
        <dd>{{ number_format_i18n($week['sent'] ?? 0) }}</dd>
      </div>
      <div>
        <dt>{{ __('Failed, 7 days', 'snapshot-core') }}</dt>
        <dd>{{ number_format_i18n($week['failed'] ?? 0) }}</dd>
      </div>
    </dl>
  @endif

  @if ($recent !== [])
    <h3>{{ __('Recent failures', 'snapshot-core') }}</h3>
    <ul class="snap-widget-events">
      @foreach ($recent as $row)
        <li>
          <a href="{!! esc_url(add_query_arg('entry', (int) $row->id, $base)) !!}">{{ wp_html_excerpt($row->subject !== '' ? (string) $row->subject : __('(no subject)', 'snapshot-core'), 50, '…') }}</a>
          <time datetime="{{ $row->created_at }}Z">{{ sprintf(__('%s ago', 'snapshot-core'), human_time_diff(strtotime($row->created_at.' UTC'))) }}</time>
        </li>
      @endforeach
    </ul>
  @endif

  @if ($connection && $connection['ok'] && $connection['credits'] !== '')
    <ul class="snap-widget-meta">
      <li>{{ __('Brevo credits:', 'snapshot-core') }} <strong>{{ $connection['credits'] }}</strong></li>
    </ul>
  @endif

  <div class="snap-widget-foot">
    <a class="button button-primary" href="{!! esc_url($base) !!}">{{ __('Open Email', 'snapshot-core') }}</a>
    @if (($day['failed'] ?? 0) > 0)
      <a class="button" href="{!! esc_url(add_query_arg('status', 'failed', $base)) !!}">{{ __('See failures', 'snapshot-core') }}</a>
    @endif
  </div>
</div>
