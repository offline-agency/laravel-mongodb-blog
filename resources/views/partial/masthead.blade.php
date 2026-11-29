{{-- @include('partial.masthead', ['image' => ..., 'title' => ..., 'subtitle' => ..., 'class' => 'site-heading|post-heading']) --}}
<header class="masthead" style="background-image: url('{{ $image }}')">
    <div class="container position-relative px-4 px-lg-5">
        <div class="row gx-4 gx-lg-5 justify-content-center">
            <div class="col-md-10 col-lg-8 col-xl-7">
                <div class="{{ $class ?? 'site-heading' }}">
                    <h1>{{ $title }}</h1>
                    @isset($subtitle)
                        <span class="subheading">{{ $subtitle }}</span>
                    @endisset
                    {{ $slot ?? '' }}
                </div>
            </div>
        </div>
    </div>
</header>
