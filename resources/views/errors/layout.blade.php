<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') — OASIS CRM</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f3ee; color: #141210; font-family: Georgia, 'Times New Roman', serif; }
        .wrap { min-height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 16px; }
        .card { width: 100%; max-width: 460px; border: 2px solid #141210; background: #fff; box-shadow: 6px 6px 0 #141210; }
        .head { display: flex; align-items: center; justify-content: space-between; border-bottom: 2px solid #141210; background: #fcc20f; padding: 10px 16px; font-family: Helvetica, Arial, sans-serif; }
        .head strong { font-size: 12px; letter-spacing: .16em; text-transform: uppercase; }
        .code { font-family: Helvetica, Arial, sans-serif; font-size: 12px; font-weight: 700; border: 2px solid #141210; background: #fff; padding: 2px 8px; }
        .body { padding: 20px 16px 16px; }
        h1 { margin: 0 0 8px; font-family: Helvetica, Arial, sans-serif; font-size: 22px; line-height: 1.25; }
        p { margin: 0 0 16px; font-size: 15px; line-height: 1.55; }
        .actions { display: grid; gap: 10px; }
        .btn { display: block; text-align: center; min-height: 48px; line-height: 48px; padding: 0 16px; border: 2px solid #141210; font-family: Helvetica, Arial, sans-serif; font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer; }
        .btn-primary { background: #fcc20f; color: #141210; }
        .btn-secondary { background: #fff; color: #141210; }
        button.btn { width: 100%; }
        .brand { text-align: center; margin-bottom: 14px; font-family: Helvetica, Arial, sans-serif; font-size: 12px; font-weight: 700; letter-spacing: .18em; text-transform: uppercase; }
    </style>
</head>
<body>
    <div class="wrap">
        <main style="width:100%;max-width:460px">
            <div class="brand">&#9670; OASIS CRM</div>
            <div class="card">
                <div class="head">
                    <strong>Pemberitahuan</strong>
                    <span class="code">@yield('code')</span>
                </div>
                <div class="body">
                    <h1>@yield('heading')</h1>
                    <p>@yield('message')</p>
                    <div class="actions">
                        @auth
                            @if(auth()->user()->hasPrimaryRole(['sales', 'sales_coordinator', 'supervisor']))
                                <a class="btn btn-primary" href="{{ route('sales-pocketbook.index') }}">Kembali ke Buku Saku</a>
                            @else
                                <a class="btn btn-primary" href="{{ route('dashboard') }}">Ke Beranda</a>
                            @endif
                        @endauth

                        @yield('actions')

                        @guest
                            <a class="btn btn-secondary" href="{{ route('login') }}">Masuk</a>
                        @endguest
                    </div>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
