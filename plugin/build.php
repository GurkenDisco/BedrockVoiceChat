<?php
declare(strict_types=1);

if($argc !== 2 || !str_ends_with($argv[1], '.phar')){
    fwrite(STDERR, "Aufruf: php -d phar.readonly=0 plugin/build.php ZIEL.phar\n");
    exit(2);
}

$target = $argv[1];
$temporary = dirname($target) . '/.BedrockVoiceChat-' . bin2hex(random_bytes(8)) . '.phar';
$archive = new Phar($temporary, 0, 'BedrockVoiceChat.phar');
$archive->startBuffering();
$archive->setStub("<?php __HALT_COMPILER(); ?>");
$archive->setSignatureAlgorithm(Phar::SHA256);
$paths = ['plugin.yml'];
foreach(['src', 'resources'] as $folder){
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/' . $folder, FilesystemIterator::SKIP_DOTS));
    foreach($files as $file){
        $paths[] = str_replace('\\', '/', substr($file->getPathname(), strlen(__DIR__) + 1));
    }
}
sort($paths, SORT_STRING);
foreach($paths as $path){
    $archive->addFile(__DIR__ . '/' . $path, $path);
    $archive[$path]->chmod(0644);
}
$archive->stopBuffering();
unset($archive);
if(!rename($temporary, $target)){
    throw new RuntimeException('PHAR konnte nicht installiert werden.');
}
echo $target, PHP_EOL;
