@php
    $isCompact = !empty($compact);
@endphp
<div style="width: 100%; border-bottom: {{ $isCompact ? '1.5px solid #94a3b8' : '2px solid #ccc' }}; padding-bottom: {{ $isCompact ? '5px' : '10px' }}; margin-bottom: {{ $isCompact ? '8px' : '20px' }};">
    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            <td style="vertical-align: top;">
                @if (isset($business) && $business->logo)
                    @php
                        $mediaDisk = config('filesystems.media_disk', config('filesystems.default', 'public'));
                        $logoContent = null;
                        $logoType = 'png';

                        if (\Illuminate\Support\Facades\Storage::disk($mediaDisk)->exists($business->logo)) {
                            $logoContent = \Illuminate\Support\Facades\Storage::disk($mediaDisk)->get($business->logo);
                            $logoType = pathinfo($business->logo, PATHINFO_EXTENSION) ?: 'png';
                        } elseif (\Illuminate\Support\Facades\Storage::disk('public')->exists($business->logo)) {
                            $logoContent = \Illuminate\Support\Facades\Storage::disk('public')->get($business->logo);
                            $logoType = pathinfo($business->logo, PATHINFO_EXTENSION) ?: 'png';
                        }

                        $mimeType = match (strtolower($logoType)) {
                            'jpg', 'jpeg' => 'image/jpeg',
                            'png' => 'image/png',
                            'webp' => 'image/webp',
                            'gif' => 'image/gif',
                            'svg' => 'image/svg+xml',
                            default => 'image/png',
                        };

                        $base64 = $logoContent ? 'data:' . $mimeType . ';base64,' . base64_encode($logoContent) : '';
                    @endphp
                    @if ($base64)
                        <img src="{{ $base64 }}" alt="{{ $business->name }}" style="max-width: {{ $isCompact ? '90px' : '150px' }}; max-height: {{ $isCompact ? '36px' : '80px' }}; object-fit: contain;">
                    @else
                        <h2 style="margin: 0; color: #333; {{ $isCompact ? 'font-size: 13px;' : '' }}">{{ $business->name ?? config('app.name', 'Sollu Indonesia') }}</h2>
                    @endif
                @else
                    @if(isset($business))
                        <h2 style="margin: 0; color: #333; {{ $isCompact ? 'font-size: 13px;' : '' }}">{{ $business->name }}</h2>
                    @else
                        @php
                            $solluPath = public_path('img/logo-colored.png');
                            $solluType = file_exists($solluPath) ? pathinfo($solluPath, PATHINFO_EXTENSION) : '';
                            $solluData = file_exists($solluPath) ? file_get_contents($solluPath) : '';
                            $solluBase64 = $solluData ? 'data:image/' . $solluType . ';base64,' . base64_encode($solluData) : '';
                        @endphp
                        @if ($solluBase64)
                            <img src="{{ $solluBase64 }}" alt="{{ config('app.name', 'Sollu Indonesia') }}" style="max-width: {{ $isCompact ? '90px' : '150px' }}; max-height: {{ $isCompact ? '36px' : '80px' }}; object-fit: contain;">
                        @else
                            <h2 style="margin: 0; color: #333; {{ $isCompact ? 'font-size: 13px;' : '' }}">{{ config('app.name', 'Sollu Indonesia') }}</h2>
                        @endif
                    @endif
                @endif
                
                @if(isset($outlet) && $outlet)
                    <div style="margin-top: {{ $isCompact ? '3px' : '10px' }}; font-size: {{ $isCompact ? '8px' : '13px' }}; line-height: {{ $isCompact ? '1.25' : '1.4' }}; color: #555;">
                        <strong style="display: {{ $isCompact ? 'inline' : 'block' }};">{{ $outlet->name }}</strong>
                        @if($outlet->address)
                            <span>{{ $isCompact ? ' • ' : '' }}{{ $outlet->address }}</span>{!! $isCompact ? '' : '<br>' !!}
                        @endif
                        @if($outlet->phone)
                            <span>{{ $isCompact ? ' • ' : '' }}Telp: {{ $outlet->phone }}</span>
                        @endif
                    </div>
                @endif
            </td>
            <td style="text-align: right; vertical-align: top;">
                <div style="font-size: {{ $isCompact ? '13.5px' : '24px' }}; font-weight: bold; color: {{ $isCompact ? '#0f172a' : '#555' }}; text-transform: uppercase;">
                    {{ $title ?? 'DOKUMEN' }}
                </div>
                @if(isset($subtitle) && $subtitle)
                    <div style="font-size: {{ $isCompact ? '8.5px' : '16px' }}; color: {{ $isCompact ? '#475569' : '#777' }}; margin-top: {{ $isCompact ? '2px' : '5px' }};">
                        {{ $subtitle }}
                    </div>
                @endif
            </td>
        </tr>
    </table>
</div>
