<?php
declare(strict_types=1);

/* Supported ACTS development compatibility families. Prefer MySQL 8.4 LTS;
   8.0 is retained for legacy demo regression only, not a new installation. */
function acts_mysql_version_supported(mixed $version): bool
{
    return is_string($version)&&preg_match('/\A8\.(?:0|4)\.\d+(?:[-+ ].*)?\z/',$version)===1&&
        stripos($version,'mariadb')===false;
}
function acts_db_connection_identity($db): array
{
    $row=mysqli_fetch_assoc(mysqli_query($db,'SELECT VERSION() AS version,@@port AS port,@@datadir AS data_directory,DATABASE() AS db_name'));
    if (!is_array($row)||!acts_mysql_version_supported($row['version']??null)) {
        throw new RuntimeException('Unsupported MySQL engine/version. No ACTS database changes made.');
    }
    return $row;
}
