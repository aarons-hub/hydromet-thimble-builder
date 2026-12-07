<?php

/**
 * Builder markup (from index.html). assets/app.js looks these elements up by ID.
 *
 * @package Hydromet_Thimble_Builder
 */
defined('ABSPATH') || exit;
?>
<div class="htb" id="htb">
  <header class="htb-head">
    <div>
      <h1>Hydromet flanged thimble builder</h1>
      <p class="htb-lede">
        Set the size, length and flanges. The model updates as you go. Download
        a CAD drawing, save the spec, or send it to us for a quote.
      </p>
    </div>
  </header>
  <div class="htb-main">
    <section class="htb-stage" aria-label="3D model">
      <div class="htb-view" id="htb-view">
        <canvas
          id="htb-canvas"
          aria-label="3D model of the thimble. Drag to rotate, scroll to zoom."
        ></canvas>
        <div class="htb-loading" id="htb-loading">Loading 3D viewer…</div>
        <div class="htb-chip" id="htb-chip"></div>
        <button class="htb-ghost htb-reset" id="htb-reset" type="button">
          Reset view
        </button>
      </div>
      <dl class="htb-facts" id="htb-facts"></dl>
    </section>
    <form
      class="htb-controls"
      id="htb-form"
      autocomplete="off"
      onsubmit="return false;"
    >
      <div class="htb-field">
        <label for="htb-dn">Nominal size</label>
        <select id="htb-dn"></select>
      </div>
      <div class="htb-field">
        <label for="htb-len">Overall length, face to face (mm)</label>
        <div class="htb-len">
          <input
            id="htb-len"
            type="number"
            inputmode="numeric"
            step="10"
            min="100"
            max="6000"
            value="600"
          />
          <input
            id="htb-len-r"
            type="range"
            step="10"
            min="100"
            max="6000"
            value="600"
            aria-label="Length slider"
          />
        </div>
        <p class="htb-note" id="htb-lennote" role="status"></p>
      </div>
      <fieldset class="htb-field">
        <legend>End A</legend>
        <div class="htb-seg" id="htb-a"></div>
      </fieldset>
      <fieldset class="htb-field">
        <legend>End B</legend>
        <div class="htb-seg" id="htb-b"></div>
        <label class="htb-check"
          ><input type="checkbox" id="htb-same" checked="" /> Same as End
          A</label
        >
      </fieldset>
      <p class="htb-fixed">
        Pipe: 316 stainless Sch10S. Flanges: 316/L flat-face plate slip-on, bolt
        holes straddling the centreline.
      </p>
      <p class="htb-note warn" id="htb-tbc" role="status"></p>
      <fieldset class="htb-field htb-otset">
        <legend>Off-takes</legend>
        <p class="htb-note">
          Threaded sockets 15–50 BSP, or a flanged branch from DN50 up to one
          size below the pipe (DN65 pipe and larger). Position is measured from
          the face of End A; clock positions are viewed from End A.
        </p>
        <div id="htb-ots"></div>
        <button class="htb-ghost" id="htb-addot" type="button">
          + Add off-take
        </button>
        <p class="htb-note" id="htb-otnote" role="status"></p>
      </fieldset>
      <div class="htb-code">
        <label for="htb-code">Design code</label>
        <div class="htb-row">
          <input id="htb-code" spellcheck="false" />
          <button class="htb-ghost" id="htb-copy" type="button">Copy</button>
        </div>
        <p class="htb-note" id="htb-codenote"></p>
      </div>
      <div class="htb-actions">
        <button class="htb-btn" id="htb-dxf" type="button">
          Download DXF drawing
        </button>
        <button class="htb-btn htb-btn2" id="htb-spec" type="button">
          Save spec sheet
        </button>
      </div>
      <p class="htb-note" id="htb-dlnote" role="status"></p>
    </form>
  </div>
</div>
