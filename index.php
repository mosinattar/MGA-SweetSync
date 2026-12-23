<?php
// MGA SweetSync Bakery Homepage
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Discover handcrafted donuts, cakes, and little sweet moments at MGA SweetSync.">
    <title>MGA SweetSync | Sweet Moments, Made Daily</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <header class="site-header">
        <div class="container navigation">
            <a class="brand" href="#home" aria-label="MGA SweetSync home">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span>MGA SweetSync</span>
            </a>
            <nav aria-label="Main navigation">
                <ul class="nav-links">
                    <li><a href="#home">Home</a></li>
                    <li><a href="#products">Products</a></li>
                    <li><a href="#about">About Us</a></li>
                    <li><a href="#contact">Contact</a></li>
                    <li><a class="nav-pill" href="#products" aria-label="Cart preview, browse products">Cart <span aria-hidden="true">0</span></a></li>
                    <li><a class="nav-strong" href="#contact" aria-label="Login is not available yet; contact MGA SweetSync">Login</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <main>
        <section class="hero" id="home" aria-labelledby="hero-title">
            <div class="container">
                <p class="eyebrow">Handcrafted with a little extra love</p>
                <h1 id="hero-title">SWEET MOMENTS</h1>
                <p class="hero-intro">Beautifully baked treats to make the everyday feel like a celebration.</p>
                <a class="hero-cta" href="#products">Explore the collection <span aria-hidden="true">&rarr;</span></a>

                <div class="hero-stage" aria-label="Chocolate and strawberry glazed donuts">
                    <span class="hero-sparkle sparkle-one floating-sparkle" aria-hidden="true">&#10022;</span>
                    <span class="hero-sparkle sparkle-two floating-sparkle sparkle-delay" aria-hidden="true">&#10022;</span>
                    <span class="hero-sparkle sparkle-three floating-sparkle" aria-hidden="true">&#10022;</span>

                    <div class="float-label float-label-left">
                        <span class="label-icon" aria-hidden="true">&#10047;</span>
                        <span><strong>Berry blush</strong><span>Strawberry glaze</span></span>
                    </div>
                    <div class="float-label float-label-right">
                        <span class="label-icon cocoa" aria-hidden="true">&#10022;</span>
                        <span><strong>Midnight cocoa</strong><span>Belgian chocolate</span></span>
                    </div>

                    <svg class="hero-art" viewBox="0 0 820 470" role="img" aria-labelledby="hero-art-title hero-art-desc">
                        <title id="hero-art-title">A pair of handcrafted SweetSync donuts</title>
                        <desc id="hero-art-desc">A chocolate-glazed donut and a pink strawberry-glazed donut with colorful sprinkles.</desc>
                        <defs>
                            <radialGradient id="dough" cx="36%" cy="28%" r="75%">
                                <stop offset="0" stop-color="#f8d5a5"/>
                                <stop offset="0.62" stop-color="#d89659"/>
                                <stop offset="1" stop-color="#9f5834"/>
                            </radialGradient>
                            <linearGradient id="choc-glaze" x1="0" y1="0" x2="0.8" y2="1">
                                <stop offset="0" stop-color="#865044"/>
                                <stop offset="0.48" stop-color="#63372d"/>
                                <stop offset="1" stop-color="#3c211b"/>
                            </linearGradient>
                            <linearGradient id="berry-glaze" x1="0" y1="0" x2="0.8" y2="1">
                                <stop offset="0" stop-color="#ffd1d6"/>
                                <stop offset="0.5" stop-color="#f39aaa"/>
                                <stop offset="1" stop-color="#d96f89"/>
                            </linearGradient>
                            <radialGradient id="hole" cx="40%" cy="35%" r="75%">
                                <stop offset="0" stop-color="#f6c991"/>
                                <stop offset="1" stop-color="#a95e38"/>
                            </radialGradient>
                        </defs>

                        <ellipse cx="413" cy="390" rx="265" ry="35" fill="#9e6470" opacity="0.13"/>

                        <g class="donut-chocolate" transform="translate(296 242) rotate(-17)">
                            <circle r="143" fill="url(#dough)"/>
                            <circle r="113" fill="url(#choc-glaze)"/>
                            <path d="M-112-23 C-106-78-63-111-10-113 C16-114 23-98 45-105 C82-117 108-91 115-58 C121-28 108-12 117 9 C128 37 108 57 84 54 C61 51 59 79 42 91 C24 103 7 87-10 91 C-34 97-40 112-63 102 C-88 91-83 68-103 55 C-124 41-120 12-108-2Z" fill="#593126"/>
                            <circle r="38" fill="#512a21"/>
                            <circle r="27" fill="url(#hole)"/>
                            <g fill="#f3c6a2">
                                <rect x="-73" y="-75" width="21" height="7" rx="3.5" transform="rotate(32 -73 -75)"/>
                                <rect x="-18" y="-91" width="20" height="7" rx="3.5" transform="rotate(-25 -18 -91)"/>
                                <rect x="52" y="-65" width="21" height="7" rx="3.5" transform="rotate(42 52 -65)"/>
                                <rect x="83" y="-10" width="20" height="7" rx="3.5" transform="rotate(-28 83 -10)"/>
                                <rect x="-92" y="12" width="20" height="7" rx="3.5" transform="rotate(25 -92 12)"/>
                                <circle cx="-52" cy="73" r="4"/>
                                <circle cx="69" cy="54" r="4"/>
                            </g>
                            <path d="M-59-92 Q-26-117 7-112" fill="none" stroke="#bd8a70" stroke-linecap="round" stroke-width="8" opacity="0.4"/>
                        </g>

                        <g class="donut-strawberry" transform="translate(535 255) rotate(15)">
                            <circle r="132" fill="url(#dough)"/>
                            <circle r="104" fill="url(#berry-glaze)"/>
                            <path d="M-103-22 C-98-72-60-101-10-104 C15-105 23-91 43-97 C75-107 100-81 105-53 C111-27 99-10 107 8 C117 34 99 53 77 50 C56 47 54 72 38 84 C21 95 6 80-10 84 C-32 89-38 103-59 94 C-82 85-78 64-96 52 C-116 39-111 11-100-2Z" fill="#f39aaa"/>
                            <circle r="35" fill="#e9889b"/>
                            <circle r="25" fill="url(#hole)"/>
                            <g fill="#fff5ec">
                                <rect x="-67" y="-66" width="19" height="6" rx="3" transform="rotate(32 -67 -66)"/>
                                <rect x="-14" y="-83" width="18" height="6" rx="3" transform="rotate(-25 -14 -83)"/>
                                <rect x="49" y="-58" width="18" height="6" rx="3" transform="rotate(42 49 -58)"/>
                                <rect x="75" y="-8" width="18" height="6" rx="3" transform="rotate(-28 75 -8)"/>
                                <rect x="-83" y="13" width="18" height="6" rx="3" transform="rotate(25 -83 13)"/>
                                <circle cx="-47" cy="67" r="3.5"/>
                                <circle cx="62" cy="49" r="3.5"/>
                            </g>
                            <path d="M-54-82 Q-24-106 5-102" fill="none" stroke="#fff1ed" stroke-linecap="round" stroke-width="7" opacity="0.58"/>
                        </g>
                    </svg>
                </div>
            </div>
        </section>

        <section class="section" id="products" aria-labelledby="products-title">
            <div class="container">
                <div class="section-heading">
                    <p class="eyebrow">A little sweetness, just for you</p>
                    <h2 id="products-title">The treat edit</h2>
                    <p>Small-batch favourites, finished by hand and made to be shared.</p>
                </div>
                <div class="product-grid">
                    <article class="product-card">
                        <div class="product-art" aria-hidden="true">
                            <svg viewBox="0 0 160 145">
                                <ellipse cx="80" cy="115" rx="49" ry="9" fill="#774338" opacity="0.12"/>
                                <circle cx="80" cy="69" r="52" fill="#c7834d"/>
                                <circle cx="80" cy="69" r="41" fill="#68382b"/>
                                <circle cx="80" cy="69" r="14" fill="#f1c99b"/>
                                <path d="M40 56 C43 32 63 21 83 27 C97 20 119 35 119 55 C120 68 108 67 106 78 C103 91 89 91 80 85 C68 96 53 86 53 75 C41 74 35 66 40 56Z" fill="#f0a0b0"/>
                                <circle cx="58" cy="47" r="3" fill="#fff4e9"/><circle cx="90" cy="37" r="3" fill="#fff4e9"/><circle cx="105" cy="59" r="3" fill="#fff4e9"/><circle cx="62" cy="77" r="3" fill="#fff4e9"/>
                            </svg>
                        </div>
                        <div class="product-info">
                            <h3>Berry Blush</h3>
                            <p>Strawberry glaze · soft vanilla crumb</p>
                        </div>
                    </article>
                    <article class="product-card">
                        <div class="product-art" aria-hidden="true">
                            <svg viewBox="0 0 160 145">
                                <ellipse cx="80" cy="115" rx="49" ry="9" fill="#774338" opacity="0.12"/>
                                <circle cx="80" cy="69" r="52" fill="#c7834d"/>
                                <circle cx="80" cy="69" r="41" fill="#4a281f"/>
                                <circle cx="80" cy="69" r="14" fill="#f1c99b"/>
                                <path d="M40 56 C43 32 63 21 83 27 C97 20 119 35 119 55 C120 68 108 67 106 78 C103 91 89 91 80 85 C68 96 53 86 53 75 C41 74 35 66 40 56Z" fill="#714538"/>
                                <rect x="55" y="42" width="17" height="5" rx="2.5" fill="#f7d1b4" transform="rotate(28 55 42)"/><rect x="88" y="36" width="17" height="5" rx="2.5" fill="#f7d1b4" transform="rotate(-22 88 36)"/><circle cx="103" cy="63" r="3" fill="#f7d1b4"/><circle cx="62" cy="76" r="3" fill="#f7d1b4"/>
                            </svg>
                        </div>
                        <div class="product-info">
                            <h3>Midnight Cocoa</h3>
                            <p>Dark chocolate · toasted cacao nibs</p>
                        </div>
                    </article>
                    <article class="product-card">
                        <div class="product-art" aria-hidden="true">
                            <svg viewBox="0 0 160 145">
                                <ellipse cx="80" cy="118" rx="42" ry="8" fill="#774338" opacity="0.12"/>
                                <path d="M43 69 Q80 79 117 69 L108 112 Q80 126 52 112Z" fill="#c7834d"/>
                                <path d="M43 69 Q80 78 117 69 L114 83 Q80 94 46 83Z" fill="#714538"/>
                                <path d="M48 53 C50 39 61 34 72 38 C80 29 94 34 97 43 C111 42 116 52 112 63 Q80 74 48 63Z" fill="#f1a4b2"/>
                                <path d="M77 42 C77 29 91 25 99 34 C107 29 117 35 115 45 C111 53 101 54 93 47Z" fill="#fff0e8"/>
                                <circle cx="76" cy="53" r="3" fill="#fff6e8"/><circle cx="99" cy="59" r="3" fill="#fff6e8"/><circle cx="88" cy="44" r="2.5" fill="#c75c76"/>
                            </svg>
                        </div>
                        <div class="product-info">
                            <h3>Rose Cloud</h3>
                            <p>Whipped vanilla · rosewater frosting</p>
                        </div>
                    </article>
                    <article class="product-card">
                        <div class="product-art" aria-hidden="true">
                            <svg viewBox="0 0 160 145">
                                <ellipse cx="80" cy="116" rx="49" ry="9" fill="#774338" opacity="0.12"/>
                                <circle cx="80" cy="70" r="49" fill="#c7834d"/>
                                <circle cx="80" cy="70" r="37" fill="#f1be83"/>
                                <circle cx="80" cy="70" r="13" fill="#f1c99b"/>
                                <path d="M45 52 C54 38 66 42 76 33 C86 44 100 35 111 49 C106 58 112 67 105 75 C96 78 95 89 83 88 C72 96 63 84 54 83 C49 74 40 67 45 52Z" fill="#f0a0b0"/>
                                <circle cx="59" cy="51" r="3" fill="#fff4e9"/><circle cx="88" cy="43" r="3" fill="#fff4e9"/><circle cx="103" cy="61" r="3" fill="#fff4e9"/><circle cx="67" cy="78" r="3" fill="#fff4e9"/>
                            </svg>
                        </div>
                        <div class="product-info">
                            <h3>Sunday Sprinkle</h3>
                            <p>Vanilla bean · tiny rainbow sprinkles</p>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <section class="section about" id="about" aria-labelledby="about-title">
            <div class="container about-inner">
                <p class="eyebrow">Made fresh, made with feeling</p>
                <h2 class="section-heading" id="about-title">A little bakery with a lot of heart</h2>
                <p>At MGA SweetSync, we believe the best memories often begin with something sweet. We make our treats in small batches, using thoughtful ingredients and a generous sprinkle of care, so every bite feels like it was made just for you.</p>
                <span class="about-signoff">With sweetness, always.</span>
            </div>
        </section>

        <section class="contact" id="contact" aria-labelledby="contact-title">
            <div class="container">
                <p class="eyebrow">Come say hello</p>
                <h2 id="contact-title">Your next sweet moment starts here.</h2>
                <p>For bakery questions and friendly hellos, get in touch with our team.</p>
                <span class="contact-link">We look forward to welcoming you.</span>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="container">
            <p>&copy; <?php echo date("Y"); ?> MGA SweetSync. Baked with love.</p>
        </div>
    </footer>
</body>
</html>
