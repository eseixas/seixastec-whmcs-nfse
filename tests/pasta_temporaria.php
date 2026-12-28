<?php
// Pasta exclusiva desta execucao, apagada no fim. ROOTDIR fica dentro dela, com o armazenamento ao lado.
$pastaTeste = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nfse-testes-' . bin2hex(random_bytes(8));
mkdir($pastaTeste . DIRECTORY_SEPARATOR . 'whmcs', 0700, true);
define('ROOTDIR', $pastaTeste . DIRECTORY_SEPARATOR . 'whmcs');

register_shutdown_function(function () use ($pastaTeste) {
    session_write_close(); // a sessao de run.php fica nesta pasta
    $itens = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($pastaTeste, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($itens as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($pastaTeste);
});
