<?php
namespace Mediavine\Create;

/**
 * Arranges the card summary. Colors, type and buttons come from the card's
 * own stylesheet, through the card's style class on the summary.
 *
 * The summary never has `.mv-create-card`: ad scripts, themes and our own
 * scripts find the card by it. The few rules it needs from there are repeated here.
 *
 * Printed with the summary, so it never shifts once drawn. Phone rules are
 * container queries: a summary in a narrow column gets them on any screen. There, a
 * Jump button that shares a row goes below the details instead of between them, also
 * on a card with nothing for the rest of that row (cs-solo).
 */
class Card_Summary_Styles {

	const CSS = <<<'CSS'
.cre-summary.cre-summary{position:static;box-sizing:border-box;width:100%;min-height:0!important;margin-top:0!important;margin-bottom:28px!important;padding:0;border:0;background:none;overflow:visible;clear:both;font-size:16px;line-height:1.4;text-align:left;box-shadow:none;container:cre-summary/inline-size}
.cre-summary *{box-sizing:border-box}
.cre-summary *::before,.cre-summary *::after{display:none;box-sizing:border-box}
.cre-summary img{max-width:100%}
.cre-summary .mv-create-wrapper.cs-in{display:flex;flex-direction:column;gap:16px;width:auto;max-width:none;min-height:0;margin:0;box-shadow:none}
.cre-summary .cs-in::before,.cre-summary .cs-in::after{content:none!important}
.cre-summary .cs-in>*{margin:0!important}
.cre-summary[data-style^=centered] .cs-in>*{padding-left:0!important;padding-right:0!important}
.cre-summary[data-frame=none] .cs-in{padding:0!important;border:0;background:none;color:inherit}
.cre-summary[data-frame=lines] .cs-in{padding:18px 0!important;border:solid rgba(127,127,127,.35);border-width:1px 0;background:none;color:inherit}
.cre-summary[data-frame=card] .cs-in{padding:22px}
.cre-summary[data-frame=card]:is([data-style=centered],[data-style=centered-dark]) .cs-in{background:var(--mv-create-base,#f4f4f4)}
.cre-summary[data-frame=card][data-style=centered-dark] .cs-in{background:var(--mv-create-base,#333);color:var(--mv-create-text,#fff)}
.cre-summary[data-frame=card][data-style=big-image] .cs-in{border:1px solid rgba(0,0,0,.12);background:#fff}
.cre-summary[data-frame=card][data-style=modern] .cs-in{border:1px solid #223030;background:var(--create-modern-secondary,#efefe9);color:#223030}
.cre-summary[data-frame=card][data-style=editorial] .cs-in{border:1px solid #e0e0e0;background:#fff}
.cre-summary.cre-summary:not([data-frame=card]){color:inherit}
.cre-summary:not([data-frame=card]) :is(.mv-create-times,.mv-create-time,.mv-create-time-label,.mv-create-time-format,.mv-reviews,.mv-reviews-reviewcount){color:inherit}
.cre-summary .cs-row{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px 10px}
.cre-summary .cs-text{display:flex;flex-wrap:wrap;align-items:center;gap:10px 22px;min-width:0}
.cre-summary :is(.cs-text,.mv-create-times):empty{display:none!important}
.cre-summary .cs-acts{display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px}
.cre-summary.cre-summary[data-align=center]{text-align:center}
.cre-summary[data-align=center] :is(.cs-row,.cs-text,.cs-acts){justify-content:center}
.cre-summary[data-align=center] .cs-row{gap:12px 24px}
.cre-summary .cs-p{margin:0;min-width:0}
.cre-summary .cs-p.mv-create-reviews{display:flex;flex:none;float:none;width:auto;max-width:100%;min-height:0!important;padding:0!important;text-align:inherit}
.cre-summary .mv-reviews,.cre-summary a.mv-reviews:is(:hover,:visited){display:inline-flex;flex-flow:row wrap;align-items:center;justify-content:flex-start;gap:4px 10px;min-height:0!important;margin:0;padding:0!important;color:inherit;text-decoration:none;box-shadow:none}
.cre-summary.cre-summary a.mv-reviews{text-decoration:none}
.cre-summary[data-align=center] .cs-p .mv-reviews{justify-content:center}
.cre-summary a.mv-reviews:hover .mv-reviews-reviewcount{text-decoration:underline;text-underline-offset:4px}
.cre-summary .mv-reviews-stars{position:relative;flex:none;width:112px!important;height:19px!important;margin:0!important}
.cre-summary .mv-stars-svg{position:absolute;top:0;left:0;width:100%!important;height:100%!important}
.cre-summary .mv-reviews-reviewcount{margin:0;font-size:15.5px;line-height:1.3}
.cre-summary .cs-lead .mv-reviews-stars{width:136px!important;height:23px!important}
.cre-summary.cre-summary .mv-create-times{display:flex;flex-flow:row wrap;justify-content:flex-start;gap:14px 26px;width:auto;margin:0;padding:0;border:0;background:none;text-align:left;container:none}
.cre-summary.cre-summary[data-align=center] .mv-create-times{justify-content:center;text-align:center}
.cre-summary.cre-summary .mv-create-times .mv-create-time{display:block;flex:0 0 auto;width:auto;min-width:0;max-width:100%;margin:0;padding:0;border:0;text-align:inherit}
.cre-summary .mv-create-time-label,.cre-summary .mv-create-time-format{text-align:inherit!important;overflow-wrap:anywhere}
.cre-summary:is([data-style^=centered],[data-style=dark],[data-style=big-image]) .mv-create-time{font-size:.9em}
.cre-summary[data-style^=centered] .mv-create-time{white-space:nowrap}
.cre-summary[data-style^=centered] .mv-create-times{gap:4px 16px!important}
.cre-summary[data-style=square] .mv-create-times .mv-create-time+.mv-create-time{padding-left:26px;border-left:1px solid rgba(127,127,127,.3)}
.cre-summary.cre-summary[data-style=modern][data-frame=card] .mv-create-times{display:grid!important;grid-template-columns:repeat(auto-fit,minmax(104px,1fr));gap:18px 10px;width:100%;padding:18px 14px;border:1px solid}
.cre-summary.cre-summary[data-style=modern][data-frame=card] .mv-create-times-6{grid-template-columns:repeat(3,1fr)}
.cre-summary.cre-summary[data-style=editorial]:not([data-frame=lines]) .mv-create-times{width:100%;padding:16px 0;border:solid #e0e0e0;border-width:1px 0}
.cre-summary .cs-quote blockquote{margin:0!important;padding:0!important;border:0!important;background:none;font-style:italic;font-size:17px;line-height:1.5;color:inherit;text-align:inherit}
.cre-summary .cs-quote blockquote::before,.cre-summary .cs-quote blockquote::after{content:none}
.cre-summary .cs-words{display:block}
.cre-summary .cs-quote cite{display:block;margin-top:6px;font-style:normal;font-size:14px;opacity:.75}
.cre-summary .cs-lead .cs-quote blockquote{font-size:21px;line-height:1.4;text-wrap:balance}
.cre-summary[data-style=editorial] .cs-lead .cs-words{font-family:Georgia,serif;font-size:23px}
.cre-summary .cs-by{display:inline-flex;align-items:center;gap:11px;font-size:15px;line-height:1.35;text-align:left}
.cre-summary .cs-by img{flex:none;width:42px;height:42px;margin:0;border-radius:50%}
.cre-summary .cs-who>span{display:block}
.cre-summary .cs-name{font-weight:600}
.cre-summary .cs-date{font-size:13.5px;opacity:.75}
.cre-summary .mv-create-jtr-wrapper{margin:0}
.cre-summary a.mv-create-button.cs-jump{position:static;display:inline-flex;align-items:center;justify-content:center;gap:9px;float:none;width:auto;min-width:0;max-width:100%;height:auto;min-height:46px;margin:0;bottom:auto;font-family:inherit;line-height:1.2;text-align:center;text-decoration:none}
.cre-summary.cre-summary:not([data-style=modern],[data-style=editorial]) a.mv-create-button.cs-jump{padding:10px 20px;font-size:15px;font-weight:600}
.cs-jump.cs-jump:where([data-style=square] *,[data-style=centered] *){background:var(--mv-create-secondary-base,#333);color:var(--mv-create-secondary-text,#fff)}
.cs-jump.cs-jump:where([data-style=square] *,[data-style=centered] *):where(:hover,:focus){background:var(--mv-create-secondary-alt,#555)}
.cs-jump.cs-jump:where([data-style=dark] *,[data-style=centered-dark] *){background:var(--mv-create-secondary-base,#777);color:var(--mv-create-secondary-text,#000)}
.cs-jump.cs-jump:where([data-style=dark] *,[data-style=centered-dark] *):where(:hover,:focus){background:var(--mv-create-secondary-alt,#999)}
.cs-jump.cs-jump:where([data-style=big-image] *){background:var(--mv-create-base,#333);color:var(--mv-create-text,#fff)}
.cs-jump.cs-jump:where([data-style=big-image] *):where(:hover,:focus){background:var(--mv-create-alt,#000)}
.cre-summary[style*="--cs-button:"] a.cs-jump.cs-jump,.cre-summary[style*="--cs-button:"] a.cs-jump.cs-jump:is(:hover,:focus,:visited){border-color:var(--cs-button)!important;background:var(--cs-button)!important;color:var(--cs-button-text)!important}
.cre-summary[style*="--cs-button:"] a.cs-jump.cs-jump:hover{filter:brightness(.92)}
.cre-summary[data-place=below][data-placed=moved]{margin-top:20px!important}
.cre-summary.cre-summary[data-place=title][data-placed=moved],[data-place=title][data-placed=moved]>.cre-summary.cre-summary{margin-top:10px!important;margin-bottom:14px!important}
.cre-summary .cs-share{display:flex;flex-wrap:wrap}
.cre-summary .mv-create-jtr-caret{flex:none;order:2;width:12px;height:12px;margin:0;padding:0;fill:currentColor}
.cre-summary a.cs-link,.cre-summary a.cs-link:is(:hover,:visited){display:inline-flex;align-items:center;gap:7px;min-height:44px;margin:0;padding:0;border:0;background:none;color:inherit;font-family:inherit;font-size:15px;font-weight:500;line-height:1.2;text-decoration:none;box-shadow:none}
.cre-summary a.cs-link:hover{text-decoration:underline;text-underline-offset:4px}
.cre-summary .cs-link>svg:not(.mv-create-jtr-caret){flex:none;width:18px;height:18px}
.cre-summary a.cs-main,.cre-summary a.cs-main:is(:hover,:visited){font-weight:650;text-decoration:underline;text-decoration-thickness:1.5px;text-underline-offset:5px}
.cre-summary a.cs-main:hover{text-decoration-thickness:2.5px}
.cre-summary a.cs-icon{position:relative;justify-content:center;width:36px}
.cre-summary .cs-icon span{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
.cre-summary a:focus-visible{outline:2px solid currentColor;outline-offset:3px}
.cre-summary[data-line="1"] .cs-row{overflow:hidden}
.cre-summary[data-line="1"] .cs-text{gap:4px 0;margin-left:-26px;font-size:15.5px;line-height:1.3}
.cre-summary[data-line="1"] .cs-text>.cs-p{position:relative;display:inline-flex;align-items:center;flex-wrap:wrap;gap:0 .35em;min-height:32px;padding-left:26px!important}
.cre-summary[data-line="1"] .cs-text>.cs-p::before{content:"";display:block!important;position:absolute;left:11px;top:50%;width:4px;height:4px;margin-top:-2px;border-radius:50%;background:currentColor;opacity:.4}
.cre-summary[data-line="1"][data-align=center] .cs-text{margin-left:0}
.cre-summary[data-line="1"][data-align=center] .cs-text>.cs-p:first-child{padding-left:0!important}
.cre-summary[data-line="1"][data-align=center] .cs-text>.cs-p:first-child::before{content:none}
.cre-summary[data-line="1"] .cs-lead .mv-reviews-stars{width:106px!important;height:18px!important}
.cre-summary[data-line="1"] a.cs-link{min-height:32px;font-size:15.5px}
.cre-summary[data-line="1"] .cs-lbl{opacity:.75}
.cre-summary[data-line="1"] .cs-by>span,.cre-summary[data-line="1"] .cs-who>span{display:inline;font-size:inherit;font-weight:inherit}
.cre-summary.cre-summary[data-style=square] :is(.mv-create-times-5,.mv-create-times-6){display:grid!important;grid-template-columns:repeat(3,auto);gap:14px 44px}
.cre-summary[data-style=square] :is(.mv-create-times-5,.mv-create-times-6) .mv-create-time+.mv-create-time{padding-left:0;border-left:0}
@container cre-summary (min-width:560.02px){
.cre-summary[data-style=square][data-align=left] .mv-create-times:not(.mv-create-times-5,.mv-create-times-6){margin-left:-27px;clip-path:inset(-9px -9px -9px 27px)}
.cre-summary[data-style=square][data-align=left] .mv-create-times:not(.mv-create-times-5,.mv-create-times-6) .mv-create-time:first-child{padding-left:26px;border-left:1px solid transparent}
}
@container cre-summary (max-width:560px){
.cre-summary.cre-summary[data-style=square] .mv-create-times.mv-create-times{display:grid!important;grid-template-columns:auto auto;justify-content:start;gap:14px 34px}
.cre-summary.cre-summary[data-style=square][data-align=center] .mv-create-times.mv-create-times:not(.mv-create-times-5,.mv-create-times-6){display:flex!important;justify-content:center}
.cre-summary.cre-summary[data-style=square][data-align=center] .mv-create-times{justify-content:center}
.cre-summary[data-style=square] .mv-create-times .mv-create-time+.mv-create-time{padding-left:0;border-left:0}
}
@container cre-summary (max-width:480px){
.cre-summary[data-line="0"] .cs-lead .mv-reviews-stars{width:112px!important;height:19px!important}
.cre-summary .cs-text+.cs-acts,.cre-summary .mv-create-times+.cs-acts{flex:1 1 100%}
.cre-summary[data-line="0"] .cs-row{display:contents}
.cre-summary[data-line="0"] :is(.cs-row>*+.cs-acts,.cs-solo>.cs-acts):has(.cs-jump){order:1}
.cre-summary .cs-acts:has(.cs-jump) .cs-go{flex:1 1 60%}
.cre-summary .cs-go .mv-create-jtr-wrapper{display:flex}
.cre-summary .cs-go a.cs-jump.cs-jump{flex:1 1 auto;padding-right:12px;padding-left:12px}
.cre-summary .cs-acts:has(.cs-jump) .cs-p:not(.cs-go){order:2}
.cre-summary.cre-summary .mv-create-times{gap:14px 22px}
.cre-summary.cre-summary[data-style=modern][data-frame=card] .mv-create-times{grid-template-columns:1fr 1fr}
.cre-summary[data-line="1"][data-align=center] .cs-text{gap:4px 20px;margin-left:0}
.cre-summary[data-line="1"][data-align=center] .cs-text>.cs-p{padding-left:0!important}
.cre-summary[data-line="1"][data-align=center] .cs-text>.cs-p::before{content:none}
}
CSS;
}
