let mix = require('laravel-mix');

// Rilis FE prod lewat satu jalur: .rilis/bin/rilis.sh (lihat RANCANGAN_RILIS_FE_PROD.md).
// mix TIDAK boleh menulis ke public/ atau resources/views/ — plugin pembersih + copy
// ke public adalah penyebab insiden 15 Des 2026 (2002 chunk + rilis terhapus).
mix.copyDirectory('tribinapp/dist/spa', 'tribinapp/dist/published');
mix.copy('tribinapp/dist/spa/index.html', 'tribinapp/dist/published/index.html');
