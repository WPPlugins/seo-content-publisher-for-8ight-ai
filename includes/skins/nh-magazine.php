<?php
/**
 * Blog index preset nh-magazine (1.10.0, 2026-10-17, Nadav): a homes-magazine front for a
 * new-home builder's posts page. The client's own colours and faces only (navy #002e57,
 * red #c4122f; DM Serif Display and Open Sans, which the theme already loads, so no font
 * is added). Every text colour passes WCAG AA on its ground. No picture is printed unless
 * the config lists it (eightai_bi_img), so a post without a vetted photograph is set as
 * type.
 *
 * Everything is scoped to #mg-blog and resets the theme rules that reach into it
 * (Astra's grey headings, list indents, button and input skins, the child theme's .row).
 */

if (!defined('ABSPATH')) exit;

add_filter('eightai_blog_index_presets', function ($presets) {
    $presets['nh-magazine'] = [
        'css'      => 'eightai_bi_css_nh_magazine',
        'defaults' => ['title' => 'News and Insights'],
    ];
    return $presets;
});

function eightai_bi_css_nh_magazine() {
    return <<<'CSS'
#mg-blog{--mg-navy:#002e57;--mg-red:#c4122f;--mg-ink:#1b2430;--mg-soft:#4a5562;--mg-stone:#f3f2ee;--mg-line:#dcdad3;--mg-serif:'DM Serif Display',Georgia,serif;--mg-sans:'Open Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;
  font-family:var(--mg-sans);color:var(--mg-ink);background:#fff;width:100%;overflow-x:clip;-webkit-font-smoothing:antialiased}
#mg-blog *,#mg-blog *::before,#mg-blog *::after{box-sizing:border-box}
#mg-blog ::selection{background:var(--mg-navy);color:#fff}
#mg-blog h1,#mg-blog h2,#mg-blog h3{font-family:var(--mg-serif);font-weight:400;color:var(--mg-navy);margin:0;text-transform:none;letter-spacing:-.01em;text-wrap:balance}
#mg-blog p{margin:0}
#mg-blog ul{list-style:none;margin:0;padding:0}
#mg-blog li{margin:0}
#mg-blog a{color:inherit;text-decoration:none}
#mg-blog a:focus-visible,#mg-blog button:focus-visible,#mg-blog input:focus-visible{outline:2px solid var(--mg-red);outline-offset:3px;border-radius:2px}
#mg-blog img{display:block;max-width:100%}
#mg-blog .mg-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
#mg-blog .mg-wrap{max-width:1240px;margin:0 auto;padding:0 32px}

/* masthead: the page's one H1, set like a magazine nameplate, no picture behind it */
#mg-blog .mg-mast{padding-top:72px}
#mg-blog .mg-mast-in{display:flex;align-items:flex-end;justify-content:space-between;gap:40px;padding-bottom:36px}
#mg-blog .mg-title{font-size:clamp(46px,7.2vw,104px);line-height:.95;letter-spacing:-.02em}
#mg-blog .mg-mast-dek{margin-top:16px;font-size:18px;line-height:1.5;color:var(--mg-soft);max-width:44ch}
#mg-blog .mg-search{display:flex;flex:0 0 auto;width:min(340px,100%);border-bottom:2px solid var(--mg-navy)}
#mg-blog .mg-search input{flex:1 1 auto;min-width:0;border:0;background:transparent;padding:10px 0;font:400 16px/1.4 var(--mg-sans);color:var(--mg-ink);box-shadow:none;border-radius:0}
#mg-blog .mg-search input::placeholder{color:#6a7380}
#mg-blog .mg-search input:focus{outline:none}
#mg-blog .mg-search:focus-within{border-bottom-color:var(--mg-red)}
#mg-blog .mg-search button{flex:0 0 auto;border:0;border-radius:0;background:transparent;color:var(--mg-red);font:700 14px/1 var(--mg-sans);letter-spacing:.06em;text-transform:uppercase;padding:10px 0 10px 16px;cursor:pointer}
#mg-blog .mg-search button:hover{color:var(--mg-navy)}

/* section bar: the navy band of the logo, carrying the categories */
#mg-blog .mg-sections{background:var(--mg-navy)}
#mg-blog .mg-sections ul{display:flex;gap:4px 34px;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch}
#mg-blog .mg-sections ul::-webkit-scrollbar{display:none}
#mg-blog .mg-sections a{display:block;padding:17px 0 14px;border-bottom:3px solid transparent;color:#fff;font:600 13.5px/1 var(--mg-sans);letter-spacing:.07em;text-transform:uppercase;white-space:nowrap;transition:border-color .2s ease}
#mg-blog .mg-sections a:hover{border-bottom-color:rgba(255,255,255,.55)}
#mg-blog .mg-sections a[aria-current="page"]{border-bottom-color:var(--mg-red)}
#mg-blog .mg-sections a:focus-visible{outline-color:#fff;outline-offset:-2px}

/* lead story */
#mg-blog .mg-lead{padding:64px 0 24px}
#mg-blog .mg-lead-in{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(0,1fr);gap:56px;align-items:center}
#mg-blog .mg-lead-media{display:block;overflow:hidden;aspect-ratio:3/2;background:var(--mg-stone)}
#mg-blog .mg-lead-media img,#mg-blog .mg-card-media img{width:100%;height:100%;object-fit:cover;transition:transform .9s cubic-bezier(.2,.7,.2,1)}
#mg-blog .mg-lead:hover .mg-lead-media img,#mg-blog .mg-card:hover .mg-card-media img{transform:scale(1.035)}
#mg-blog .mg-lead-title{font-size:clamp(32px,3.4vw,48px);line-height:1.06}
#mg-blog .mg-lead .mg-dek{margin-top:20px;font-size:18px;line-height:1.6;color:var(--mg-ink);max-width:46ch}
#mg-blog .mg-lead .mg-meta{margin-top:20px}
#mg-blog .mg-read{margin-top:28px}
#mg-blog .mg-read a{display:inline-block;padding:13px 22px;background:var(--mg-red);color:#fff;font:700 13.5px/1 var(--mg-sans);letter-spacing:.07em;text-transform:uppercase;transition:background-color .2s ease}
#mg-blog .mg-read a:hover{background:var(--mg-navy)}

/* titles: a calm underline on hover, in the brand red */
#mg-blog h2 a,#mg-blog h3 a{background-image:linear-gradient(var(--mg-red),var(--mg-red));background-size:0 2px;background-repeat:no-repeat;background-position:0 100%;transition:background-size .35s ease}
#mg-blog h2 a:hover,#mg-blog h3 a:hover,#mg-blog .mg-card:hover h3 a,#mg-blog .mg-lead:hover h2 a{background-size:100% 2px}

#mg-blog .mg-meta{font-size:14px;line-height:1.5;color:var(--mg-soft)}
#mg-blog .mg-meta a{color:var(--mg-red);font-weight:600}
#mg-blog .mg-meta a:hover{color:var(--mg-navy)}
#mg-blog .mg-dek{font-size:16px;line-height:1.6;color:var(--mg-ink)}

/* section headings: a heavy navy rule over the name, like a magazine's section opener */
#mg-blog .mg-h{font-size:clamp(28px,2.6vw,38px);line-height:1.1;padding-top:18px;border-top:3px solid var(--mg-navy);margin-bottom:36px}
#mg-blog .mg-latest{padding:72px 0 24px}
#mg-blog .mg-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:56px 36px}
#mg-blog .mg-card{display:flex;flex-direction:column;min-width:0}
#mg-blog .mg-card-media{display:block;overflow:hidden;aspect-ratio:4/3;background:var(--mg-stone);margin-bottom:20px}
#mg-blog .mg-card-title{font-size:25px;line-height:1.18}
#mg-blog .mg-card .mg-dek{margin-top:12px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
#mg-blog .mg-card .mg-meta{margin-top:14px}

/* the press: a stone band, four columns of type */
#mg-blog .mg-news{background:var(--mg-stone);padding:72px 0 80px;margin-top:72px}
#mg-blog .mg-news-list{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:40px 36px}
#mg-blog .mg-news-item{min-width:0}
#mg-blog .mg-news-title{font-size:23px;line-height:1.2}
#mg-blog .mg-source{margin-top:14px;color:var(--mg-red);font-weight:600}

/* the archive: an index of titles in two columns */
#mg-blog .mg-archive{padding:80px 0 96px}
#mg-blog .mg-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:56px}
#mg-blog .mg-row{padding:22px 0 24px;border-top:1px solid var(--mg-line);min-width:0}
#mg-blog .mg-row-title{font-size:23px;line-height:1.22}
#mg-blog .mg-row .mg-meta{margin-top:8px}
#mg-blog .mg-more{margin-top:40px}
#mg-blog .mg-more a{color:var(--mg-red);font:700 14px/1 var(--mg-sans);letter-spacing:.07em;text-transform:uppercase;border-bottom:2px solid currentColor;padding-bottom:6px}
#mg-blog .mg-more a:hover{color:var(--mg-navy)}
#mg-blog .mg-filtered{padding-top:64px}
#mg-blog .mg-filtered .mg-latest{padding-top:0}
#mg-blog .mg-h-page{border-top:0;padding-top:0;font-size:clamp(32px,3.2vw,46px)}
#mg-blog .mg-none{font-size:18px;line-height:1.6}
#mg-blog .mg-none a{color:var(--mg-red);font-weight:600;text-decoration:underline;text-underline-offset:3px}

@media (max-width:1080px){
  #mg-blog .mg-news-list{grid-template-columns:repeat(2,minmax(0,1fr))}
  #mg-blog .mg-lead-in{gap:36px}
}
@media (max-width:860px){
  #mg-blog .mg-wrap{padding:0 20px}
  #mg-blog .mg-mast{padding-top:40px}
  #mg-blog .mg-mast-in{flex-direction:column;align-items:stretch;gap:24px;padding-bottom:24px}
  #mg-blog .mg-search{width:100%}
  #mg-blog .mg-sections ul{gap:4px 22px;padding-right:20px}
  #mg-blog .mg-sections a{font-size:12.5px;padding:16px 0 13px}
  #mg-blog .mg-lead{padding-top:0}
  #mg-blog .mg-lead-in{grid-template-columns:minmax(0,1fr);gap:24px;padding:0}
  #mg-blog .mg-lead-media{aspect-ratio:4/3}
  #mg-blog .mg-lead-text{padding:0 20px}
  #mg-blog .mg-lead-title{font-size:32px;line-height:1.1}
  #mg-blog .mg-lead .mg-dek{font-size:17px}
  #mg-blog .mg-grid{grid-template-columns:minmax(0,1fr);gap:44px}
  #mg-blog .mg-card-media{aspect-ratio:3/2;margin-bottom:16px}
  #mg-blog .mg-card-title{font-size:24px}
  /* after the first story, the phone gets a compact index: picture left, title right */
  #mg-blog .mg-grid{gap:28px}
  #mg-blog .mg-card+.mg-card{display:grid;grid-template-columns:minmax(0,1fr) 116px;column-gap:16px;align-items:start}
  #mg-blog .mg-card+.mg-card .mg-card-media{grid-column:2;grid-row:1/span 2;aspect-ratio:1/1;margin:0}
  #mg-blog .mg-card+.mg-card .mg-card-title{grid-column:1;grid-row:1;font-size:20px;line-height:1.2}
  #mg-blog .mg-card+.mg-card .mg-dek{display:none}
  #mg-blog .mg-card+.mg-card .mg-meta{grid-column:1;grid-row:2;margin-top:8px;font-size:13px}
  #mg-blog .mg-card:first-child{margin-bottom:12px}
  #mg-blog .mg-latest{padding-top:56px}
  #mg-blog .mg-h{margin-bottom:28px}
  #mg-blog .mg-news{padding:56px 0 60px;margin-top:56px}
  #mg-blog .mg-news-list{grid-template-columns:minmax(0,1fr);gap:28px}
  #mg-blog .mg-news-title{font-size:22px}
  #mg-blog .mg-archive{padding:56px 0 72px}
  #mg-blog .mg-list{grid-template-columns:minmax(0,1fr)}
  #mg-blog .mg-row-title{font-size:21px}
  #mg-blog .mg-filtered{padding-top:40px}
}
@media (prefers-reduced-motion:reduce){
  #mg-blog *{transition:none!important}
  #mg-blog .mg-lead:hover .mg-lead-media img,#mg-blog .mg-card:hover .mg-card-media img{transform:none}
}
CSS;
}
