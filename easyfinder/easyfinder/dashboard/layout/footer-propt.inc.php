   <!--**********************************
        Main wrapper end
    ***********************************-->

    <!--**********************************
        Scripts
    ***********************************-->
    <!-- Required vendors -->
 <script src="//cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="js/plugins-init/sweetalert.init.js"></script>

    
    <script src="vendor/global/global.min.js"></script>
	<script src="vendor/bootstrap-select/dist/js/bootstrap-select.min.js"></script>
	<script src="vendor/chart.js/Chart.bundle.min.js"></script>
    <script src="js/custom.min.js"></script>
	<script src="js/deznav-init.js"></script>
	
	<!-- Counter Up -->
    <script src="vendor/waypoints/jquery.waypoints.min.js"></script>
    <script src="vendor/jquery.counterup/jquery.counterup.min.js"></script>	
		
	<!-- Apex Chart -->
	<script src="vendor/apexchart/apexchart.js"></script>	
	
	<!-- Chart piety plugin files -->
	<script src="vendor/peity/jquery.peity.min.js"></script>
	
	<!-- Dashboard 1 -->
	<script src="js/dashboard/dashboard-1.js?<?= time() ?>"></script>


	 <!-- Jquery Validation -->
    <script src="vendor/jquery-validation/jquery.validate.min.js"></script>
    <!-- Form validate init -->
    <script src="js/plugins-init/jquery.validate-init.js"></script>


     <!-- Toastr -->
    <script src="vendor/toastr/js/toastr.min.js"></script>

    <!-- All init script -->
    <script src="js/plugins-init/toastr-init.js"></script>

  <!-- Summernote -->
    <script src="vendor/summernote/js/summernote.min.js"></script>
    <!-- Summernote init -->
    <script src="js/plugins-init/summernote-init.js"></script>

    
    <!-- Datatable -->
    <script src="vendor/datatables/js/jquery.dataTables.min.js"></script>
    <script src="js/plugins-init/datatables.init.js"></script>
    <script src="vendor/jquery-steps/build/jquery.steps.min.js"></script>

    <!-- Form step init -->
    <script src="js/plugins-init/jquery-steps-init.js"></script>
       <script src="js/encrypt_data_mmmmmmmmmmmmmddddddddddddddddddd.js"></script>




  



<?php if (count($SITE_ERRORS) > 0): ?>
        <?php foreach ($SITE_ERRORS as $error): ?>
     
     <script type="text/javascript">
     
                toastr.error("<?= strip_tags($error) ?>", "Error Occurs!", {
                    positionClass: "toast-top-right",
                    timeOut: 5e3,
                    closeButton: !0,
                    debug: !1,
                    newestOnTop: !0,
                    progressBar: !0,
                    preventDuplicates: !0,
                    onclick: null,
                    showDuration: "300",
                    hideDuration: "1000",
                    extendedTimeOut: "1000",
                    showEasing: "swing",
                    hideEasing: "linear",
                    showMethod: "fadeIn",
                    hideMethod: "fadeOut",
                    tapToDismiss: !1
                })
         
</script>
   
        <?php endforeach ?>
    <?php endif ?>
<?php if (count($SITE_SUCCESS) > 0): ?>
        <?php foreach ($SITE_SUCCESS as $good): ?>
             
  <script type="text/javascript">
     
                toastr.success("<?= strip_tags($good) ?>", "Good Job", {
                    positionClass: "toast-top-right",
                    timeOut: 5e3,
                    closeButton: !0,
                    debug: !1,
                    newestOnTop: !0,
                    progressBar: !0,
                    preventDuplicates: !0,
                    onclick: null,
                    showDuration: "300",
                    hideDuration: "1000",
                    extendedTimeOut: "1000",
                    showEasing: "swing",
                    hideEasing: "linear",
                    showMethod: "fadeIn",
                    hideMethod: "fadeOut",
                    tapToDismiss: !1
                })
         
</script>
        <?php endforeach ?>
    <?php endif ?>




<!-- ======== EasyFinder PWA ======== -->
<style>
#efpwa{display:none;position:fixed;top:0;left:0;right:0;z-index:999999;
  background:linear-gradient(135deg,#002a14,#002244);color:#fff;
  padding:12px 16px 16px;border-bottom:2px solid rgba(16,213,150,.5);
  box-shadow:0 8px 32px rgba(0,0,0,.5);
  animation:efDown .4s cubic-bezier(.175,.885,.32,1.1);}
@keyframes efDown{from{transform:translateY(-100%)}to{transform:translateY(0)}}
#efpwa .ef-wrap{max-width:960px;margin:0 auto;}
#efpwa .ef-top{display:flex;align-items:center;gap:12px;margin-bottom:8px;}
#efpwa img{width:44px;height:44px;border-radius:11px;flex-shrink:0;border:1px solid rgba(16,213,150,.45);object-fit:cover;}
#efpwa .ef-badge{font-size:10px;font-weight:700;color:#10d596;text-transform:uppercase;letter-spacing:.08em;}
#efpwa .ef-title{font-weight:800;font-size:15px;color:#fff;line-height:1.3;margin-top:2px;}
#efpwa .ef-body{font-size:12px;color:rgba(255,255,255,.8);line-height:1.65;margin-bottom:8px;}
#efpwa .ef-chips{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;}
#efpwa .ef-chip{background:rgba(16,213,150,.1);border:1px solid rgba(16,213,150,.3);color:#10d596;padding:2px 9px;border-radius:50px;font-size:11px;font-weight:700;}
#efpwa .ef-chip.blue{background:rgba(38,150,218,.1);border-color:rgba(38,150,218,.3);color:#2696da;}
#efpwa .ef-chip.purple{background:rgba(139,92,246,.1);border-color:rgba(139,92,246,.3);color:#a78bfa;}
#efpwa .ef-btns{display:flex;gap:8px;align-items:center;}
#efpwa .ef-yes{background:linear-gradient(135deg,#10d596,#059669);color:#fff;border:none;
  border-radius:8px;padding:10px 20px;font-weight:800;font-size:13px;cursor:pointer;
  box-shadow:0 4px 14px rgba(16,213,150,.4);flex:1;transition:all .2s;}
#efpwa .ef-yes:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(16,213,150,.6);}
#efpwa .ef-no{background:rgba(255,255,255,.08);color:rgba(255,255,255,.7);
  border:1px solid rgba(255,255,255,.2);border-radius:8px;padding:10px 13px;
  font-size:18px;cursor:pointer;line-height:1;transition:all .2s;flex-shrink:0;}
#efpwa .ef-no:hover{background:rgba(255,255,255,.15);}
#efpwa-ios{display:none;position:fixed;top:0;left:0;right:0;z-index:999999;
  background:linear-gradient(135deg,#002a14,#002244);color:#fff;
  padding:14px 20px 18px;text-align:center;
  border-bottom:2px solid rgba(16,213,150,.5);
  box-shadow:0 8px 24px rgba(0,0,0,.5);
  animation:efDown .4s cubic-bezier(.175,.885,.32,1.1);}
#efpwa-ios .ef-close{position:absolute;top:10px;right:14px;background:transparent;
  color:rgba(255,255,255,.6);border:none;font-size:22px;cursor:pointer;}
#efpwa-ios .ef-ihead{font-weight:800;font-size:15px;margin-bottom:6px;}
#efpwa-ios .ef-ibody{font-size:13px;color:rgba(255,255,255,.8);line-height:1.75;}
#efpwa-ios kbd{background:rgba(255,255,255,.15);padding:2px 8px;border-radius:5px;font-family:inherit;color:#fff;}
</style>

<div id="efpwa">
  <div class="ef-wrap">
    <div class="ef-top">
      <img src="<?= SITE_URL ?>easyfinder/dashboard/images/icons/icon-72x72.png" alt="EasyFinder">
      <div>
        <div class="ef-badge">&#x1F1F3;&#x1F1EC; Nigeria&rsquo;s #1 VTU Platform</div>
        <div class="ef-title">Welcome to EasyFinder!</div>
      </div>
      <button class="ef-no" id="efDismiss" style="margin-left:auto">&times;</button>
    </div>
    <div class="ef-body">
      Buy <strong style="color:#fff">Cheap Data</strong>, top up <strong style="color:#fff">Airtime</strong>, pay <strong style="color:#fff">DSTV &amp; GOTV</strong>, settle <strong style="color:#fff">Electricity</strong> bills, get <strong style="color:#fff">Exam Pins</strong> &amp; send <strong style="color:#fff">Bulk SMS</strong> &mdash; all instant, at the best rates in Nigeria. Install for 24/7 access.
    </div>
    <div class="ef-chips">
      <span class="ef-chip">&#x1F4F6; Data</span>
      <span class="ef-chip">&#x1F4F1; Airtime</span>
      <span class="ef-chip blue">&#x1F4FA; Cable TV</span>
      <span class="ef-chip blue">&#x26A1; Electricity</span>
      <span class="ef-chip purple">&#x1F4DD; Exam Pins</span>
      <span class="ef-chip purple">&#x1F4AC; Bulk SMS</span>
    </div>
    <div class="ef-btns">
      <button class="ef-yes" id="efInstall">&#x1F4F2; Install EasyFinder App &mdash; Free</button>
    </div>
  </div>
</div>

<div id="efpwa-ios">
  <button class="ef-close" id="efIosDismiss">&times;</button>
  <div style="display:flex;align-items:center;gap:10px;justify-content:center;margin-bottom:10px;">
    <img src="<?= SITE_URL ?>easyfinder/dashboard/images/icons/icon-72x72.png" alt="" style="width:40px;height:40px;border-radius:10px;border:1px solid rgba(16,213,150,.4);">
    <div>
      <div style="font-size:10px;color:#10d596;font-weight:700;text-transform:uppercase;letter-spacing:.07em;">&#x1F1F3;&#x1F1EC; Nigeria&rsquo;s #1 VTU Platform</div>
      <div class="ef-ihead" style="margin-bottom:0;">Welcome to EasyFinder!</div>
    </div>
  </div>
  <div class="ef-ibody" style="margin-bottom:8px;">Buy Data, Airtime, Pay DSTV, Electricity &amp; more &mdash; all instant.<br>Install our app for 24/7 fast access.</div>
  <div class="ef-ibody">Tap <kbd>&#x2B06; Share</kbd> &nbsp;&rarr;&nbsp; <kbd>Add to Home Screen</kbd></div>
</div>

<script>
(function(){
  var SW='<?= SITE_URL ?>easyfinder/dashboard/sw.js';
  var SCOPE='<?= SITE_URL ?>easyfinder/dashboard/';
  var DKEY='efPwaDismissed', DHRS=24, deferred=null;

  function isIOS(){return /iphone|ipad|ipod/i.test(navigator.userAgent)&&!window.MSStream;}
  function isStandalone(){return navigator.standalone===true||window.matchMedia('(display-mode:standalone)').matches;}
  function wasDismissed(){var t=parseInt(localStorage.getItem(DKEY)||'0',10);return t&&(Date.now()-t)/36e5<DHRS;}
  function markDismissed(){localStorage.setItem(DKEY,Date.now());}
  function show(id){var el=document.getElementById(id);if(el)el.style.display='block';}
  function hide(id){var el=document.getElementById(id);if(el)el.style.display='none';}

  if('serviceWorker' in navigator){
    window.addEventListener('load',function(){
      navigator.serviceWorker.register(SW,{scope:SCOPE})
        .then(function(r){console.log('[EF-PWA] scope:',r.scope);})
        .catch(function(e){console.warn('[EF-PWA] SW error:',e);});
    });
  }

  if(isStandalone()) return;

  if(isIOS()){
    if(!wasDismissed()) show('efpwa-ios');
    var ic=document.getElementById('efIosDismiss');
    if(ic) ic.addEventListener('click',function(){hide('efpwa-ios');markDismissed();});
    return;
  }

  window.addEventListener('beforeinstallprompt',function(e){
    e.preventDefault(); deferred=e;
    if(!wasDismissed()) show('efpwa');
  });

  window.addEventListener('load',function(){
    setTimeout(function(){
      var b=document.getElementById('efpwa');
      if(b&&b.style.display!=='block'&&!isStandalone()&&!wasDismissed()){
        document.getElementById('efInstall').textContent='Add to Home Screen';
        show('efpwa');
      }
    },2000);
  });

  var instBtn=document.getElementById('efInstall');
  if(instBtn) instBtn.addEventListener('click',function(){
    if(deferred){
      deferred.prompt();
      deferred.userChoice.then(function(c){if(c.outcome==='accepted')hide('efpwa');deferred=null;});
    } else {
      alert('To install: tap your browser menu \u2192 "Add to Home Screen" or "Install app".');
    }
  });

  var dis=document.getElementById('efDismiss');
  if(dis) dis.addEventListener('click',function(){hide('efpwa');markDismissed();});

  window.addEventListener('appinstalled',function(){hide('efpwa');deferred=null;});
}());
</script>
<!-- ======== /EasyFinder PWA ======== -->
