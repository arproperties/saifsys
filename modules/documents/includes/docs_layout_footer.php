        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/lucide@0.469.0/dist/umd/lucide.min.js"></script>
<script src="<?= h($coAssets) ?>/construction-ui-v2.js?v=20260729-light1"></script>
<script>
(function () {
    var sidebar = document.getElementById('co-sidebar');
    var overlay = document.getElementById('co-sidebar-overlay');
    var btn = document.getElementById('co-mobile-menu-btn');
    function close() { sidebar.classList.remove('mobile-open'); overlay.classList.remove('show'); }
    if (btn) btn.addEventListener('click', function () {
        var open = !sidebar.classList.contains('mobile-open');
        sidebar.classList.toggle('mobile-open', open);
        overlay.classList.toggle('show', open);
    });
    if (overlay) overlay.addEventListener('click', close);
})();
</script>
<?= $pageScripts ?? '' ?>
</body>
</html>
