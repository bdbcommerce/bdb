@extends('admin.layout')
@section('title', 'Settings')
@section('heading', 'Settings')

@section('content')
<div class="w-full space-y-8">
    @foreach($sections as $section)
        <section aria-labelledby="settings-{{ $loop->index }}">
            <div class="mb-3">
                <h2 id="settings-{{ $loop->index }}" class="text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ $section['title'] }}</h2>
                <p class="text-sm text-slate-500 mt-1">{{ $section['text'] }}</p>
            </div>
            <ul role="list" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                @foreach($section['cards'] as $card)
                    <li>
                        <a href="{{ $card['url'] }}"
                           class="group flex h-full items-start gap-3 bg-white border border-slate-200 rounded-xl p-4 hover:border-slate-400
                                  focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-400">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <h3 class="text-sm font-semibold text-slate-900">{{ $card['title'] }}</h3>
                                    @if($card['state'])
                                        <span class="text-[11px] font-medium rounded-full px-2 py-0.5 {{ $card['good'] ? 'bg-slate-900 text-white' : 'border border-slate-300 text-slate-500' }}">{{ $card['state'] }}</span>
                                    @endif
                                </div>
                                <p class="text-sm text-slate-500 mt-1">{{ $card['text'] }}</p>
                            </div>
                            <svg class="w-4 h-4 mt-0.5 shrink-0 text-slate-300 group-hover:text-slate-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5"/>
                            </svg>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
</div>
@endsection
