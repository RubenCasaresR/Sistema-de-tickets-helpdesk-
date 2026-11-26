<?php $__footerAuthenticated = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true; ?>
</main>
<?php if ($__footerAuthenticated): ?>
<footer class="site-footer">
    <span>&copy; <?= date('Y') ?> HelpDesk System</span>
    <span class="footer-status">Entorno operativo</span>
</footer>
</div>
</div>
<?php endif; ?>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.0/Sortable.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="<?= url('assets/js/upload.js') ?>"></script>
<script src="<?= url('assets/js/app.js') ?>"></script>
</body>
</html>
