<script>{!! file_get_contents(resource_path('js/tracking/beforeSend.js')) !!}</script>
@if(app()->isProduction())
    <script defer src="https://metrics.blt950.com/script.js" data-website-id="{{ config('umami.website_id_prod') }}" data-domains="where2fly.today" data-performance="true" data-before-send="w2fBeforeSend"></script>
@else
    <meta name="robots" content="noindex">
    <script defer src="https://metrics.blt950.com/script.js" data-website-id="{{ config('umami.website_id_dev') }}" data-before-send="w2fBeforeSend"></script>
@endif
