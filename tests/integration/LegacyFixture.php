<?php
declare(strict_types=1);

/**
 * Source installs of the historical products for the migration tests (doc/legacy-upgrades.md, section 9). The old
 * PHP never runs: each install is the release tree from its tag, its database built from that tree's own
 * kernel_schema.sql + cleandata.sql (the version row as the release wrote it), settings as its setup wizard wrote them
 * (ezmysql, the site and admin siteaccesses, an own extension and an own design), and seeded content with a stored
 * image under var/, so the counts and the file paths are real. A hybrid is the community project skeleton around it.
 */
final class LegacyFixture
{
    /** The legacy tree of a tag of ezsystems/ezpublish-legacy (or another repository), downloaded once. */
    public static function seed(string $tag, string $repo = 'ezsystems/ezpublish-legacy'): string
    {
        $seed = Fixture::dir() . '/seeds/legacy-' . str_replace('/', '_', $repo) . '-' . $tag;
        if (is_file($seed . '/.xne-seed-ready')) {
            return $seed;
        }
        $tgz = Fixture::dir() . '/cache/legacy-' . str_replace('/', '_', $repo) . '-' . $tag . '.tar.gz';
        \Xne\Fs::mkdir(dirname($tgz));
        if (!is_file($tgz)) {
            Fixture::sh(['curl', '-sSfL', '-o', $tgz . '.part', 'https://codeload.github.com/' . $repo . '/tar.gz/' . rawurlencode($tag)], null, 1800);
            rename($tgz . '.part', $tgz);
        }
        \Xne\Fs::mkdir($seed);
        Fixture::sh(['tar', '-xzf', $tgz, '-C', $seed, '--strip-components=1'], null, 1800);
        file_put_contents($seed . '/.xne-seed-ready', date('c') . "\n");
        return $seed;
    }

    /**
     * A legacy-only install of $seed at installs/<run>/<name> with its own database. $engine mysql or postgresql.
     * @return string the install root
     */
    public static function install(string $name, string $seed, string $engine, string $root = ''): string
    {
        $root = $root !== '' ? $root : Fixture::dir() . '/installs/' . Fixture::run() . '/' . $name;
        if (is_dir($root)) {
            throw new TestFailure("$root exists already (XNE_IT_RUN reused?)");
        }
        Fixture::copyTree($seed, $root);
        $db = Fixture::dbName($name);
        if ($engine === 'mysql') {
            $pw = Fixture::secret('mysql');
            $a = Fixture::mysqlAdmin();
            $a->exec("DROP DATABASE IF EXISTS `$db`");
            // as most sites of the era: the database in utf8 (three bytes)
            $a->exec("CREATE DATABASE `$db` CHARACTER SET utf8 COLLATE utf8_general_ci");
            foreach (Fixture::server('mysql') !== null ? ['%'] : ['localhost', '127.0.0.1'] as $h) {
                $a->exec("CREATE USER IF NOT EXISTS 'xne_test'@'$h' IDENTIFIED BY " . $a->quote($pw));
                $a->exec("ALTER USER 'xne_test'@'$h' IDENTIFIED BY " . $a->quote($pw));
                $a->exec("GRANT ALL PRIVILEGES ON `xne\\_test\\_%`.* TO 'xne_test'@'$h'");
            }
            $set = "DatabaseImplementation=ezmysql\nServer=127.0.0.1\nPort=3306\nUser=xne_test\nPassword=$pw\nDatabase=$db\nCharset=utf-8\nSocket=disabled\n";
            $pdo = new \PDO("mysql:host=127.0.0.1;port=3306;dbname=$db;charset=utf8", 'xne_test', $pw);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->exec("SET SESSION sql_mode = ''");
            Fixture::load($pdo, [$root . '/kernel/sql/mysql/kernel_schema.sql', $root . '/kernel/sql/common/cleandata.sql'], true);
        } elseif ($engine === 'postgresql') {
            [$host, $port, $user, $pass] = Fixture::pgConn();
            if (Fixture::server('postgresql') === null) {
                Fixture::pgAdmin("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'root') THEN CREATE ROLE root LOGIN; END IF; END \$\$");
            }
            Fixture::pgAdmin("DROP DATABASE IF EXISTS $db");
            Fixture::pgAdmin("CREATE DATABASE $db OWNER $user ENCODING 'UTF8' TEMPLATE template0");
            Fixture::pgAdminIn($db, 'CREATE EXTENSION IF NOT EXISTS pgcrypto');
            $set = "DatabaseImplementation=ezpostgresql\nServer=$host\nPort=$port\nUser=$user\nPassword=$pass\nDatabase=$db\nCharset=utf-8\n";
            $pdo = new \PDO("pgsql:host=$host;port=$port;dbname=$db", $user, $pass);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            Fixture::loadConverted($pdo, [$root . '/kernel/sql/postgresql/kernel_schema.sql', $root . '/kernel/sql/common/cleandata.sql']);
            $pdo->exec("DO \$\$ DECLARE r record; BEGIN FOR r IN SELECT table_name AS t, column_name AS c,
                substring(column_default from 'nextval\\(+''([^'']+)''') AS s FROM information_schema.columns
                WHERE table_schema = current_schema() AND column_default LIKE 'nextval(%' LOOP
                EXECUTE format('SELECT setval(%L, COALESCE((SELECT max(%I) FROM %I), 0) + 1, false)', r.s, r.c, r.t);
                END LOOP; END \$\$");
        } else {
            throw new TestFailure("no historical chain for $engine");
        }
        // settings as the setup wizard of the 4.x / 5.x line wrote them (a plain site + admin), an own extension and design
        \Xne\Fs::atomicWrite($root . '/settings/override/site.ini.append.php', "<?php /* #?ini charset=\"utf-8\"?\n\n[DatabaseSettings]\n$set\n"
            . "[ExtensionSettings]\nActiveExtensions[]\nActiveExtensions[]=ezjscore\nActiveExtensions[]=ezoe\nActiveExtensions[]=mysite\n\n"
            . "[SiteSettings]\nDefaultAccess=site\nSiteList[]\nSiteList[]=site\nSiteList[]=admin\nSiteURL=xne-legacy-test.invalid\n\n"
            . "[SiteAccessSettings]\nCheckValidity=false\nAvailableSiteAccessList[]\nAvailableSiteAccessList[]=site\nAvailableSiteAccessList[]=admin\nMatchOrder=uri\nURIMatchType=element\nURIMatchElement=1\n\n"
            . "[FileSettings]\nVarDir=var/site\n\n[MailSettings]\nTransport=file\nAdminEmail=nobody@xne-legacy-test.invalid\n*/ ?>\n", 0640);
        \Xne\Fs::atomicWrite($root . '/settings/override/i18n.ini.append', "[CharacterSettings]\nCharset=utf-8\n");
        \Xne\Fs::atomicWrite($root . '/settings/siteaccess/site/site.ini.append.php', "<?php /* #?ini charset=\"utf-8\"?\n[SiteSettings]\nSiteName=Legacy test\nIndexPage=/content/view/full/2/\n"
            . "[DesignSettings]\nSiteDesign=mysite\nAdditionalSiteDesignList[]\nAdditionalSiteDesignList[]=base\n[RegionalSettings]\nLocale=eng-GB\nContentObjectLocale=eng-GB\nSiteLanguageList[]=eng-GB\n*/ ?>\n");
        \Xne\Fs::atomicWrite($root . '/settings/siteaccess/admin/site.ini.append.php', "<?php /* #?ini charset=\"utf-8\"?\n[SiteSettings]\nSiteName=Legacy test admin\nLoginPage=custom\n"
            . "[SiteAccessSettings]\nRequireUserLogin=true\nShowHiddenNodes=true\n[DesignSettings]\nSiteDesign=admin\n[RegionalSettings]\nLocale=eng-GB\nContentObjectLocale=eng-GB\nSiteLanguageList[]=eng-GB\n*/ ?>\n");
        \Xne\Fs::atomicWrite($root . '/extension/mysite/settings/design.ini.append.php', "<?php /*\n[ExtensionSettings]\nDesignExtensions[]=mysite\n*/ ?>\n");
        \Xne\Fs::atomicWrite($root . '/extension/mysite/design/mysite/templates/pagelayout.tpl', "<!DOCTYPE html><html><head><title>{\$site.title|wash}</title></head><body>{\$module_result.content}</body></html>\n");
        \Xne\Fs::atomicWrite($root . '/extension/mysite/autoloads/mysiteoperators.php', "<?php\n\$eZTemplateOperatorArray = array();\n");
        \Xne\Fs::atomicWrite($root . '/design/oldsite/templates/page_head.tpl', "<title>old design</title>\n");
        // a stored image (the path is what VarDir makes it)
        \Xne\Fs::atomicWrite($root . '/var/site/storage/images/xne-test/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        \Xne\Fs::atomicWrite($root . '/var/site/cache/template/stale.php', "<?php // a cache file that must not be carried\n");
        return $root;
    }

    /**
     * A 5.x hybrid project: the community project skeleton (ezpublish/ with ezpublish.yml and parameters.yml, web/,
     * src/) around a legacy install of $seed; the legacy INI has no database settings, as in a real hybrid.
     */
    public static function hybrid(string $name, string $seed, string $engine): string
    {
        $proj = Fixture::dir() . '/installs/' . Fixture::run() . '/' . $name;
        $legacy = self::install($name, $seed, $engine, $proj . '/ezpublish_legacy');
        $ini = (string) file_get_contents($legacy . '/settings/override/site.ini.append.php');
        $db = \Xne\Ini::load([$legacy . '/settings/override/site.ini.append.php']);
        $params = ['database_driver' => $engine === 'mysql' ? 'pdo_mysql' : 'pdo_pgsql', 'database_host' => (string) $db->get('DatabaseSettings', 'Server', ''),
            'database_port' => (string) $db->get('DatabaseSettings', 'Port', ''), 'database_name' => (string) $db->get('DatabaseSettings', 'Database', ''),
            'database_user' => (string) $db->get('DatabaseSettings', 'User', ''), 'database_password' => (string) $db->get('DatabaseSettings', 'Password', ''),
            'secret' => bin2hex(random_bytes(20)), 'locale_fallback' => 'en'];
        // the legacy INI of a hybrid had no database: Symfony injected it
        $ini = (string) preg_replace('/\[DatabaseSettings\].*?(?=\n\[)/s', "[DatabaseSettings]\nDatabaseImplementation=ezmysqli\nDatabase=\n", $ini);
        \Xne\Fs::atomicWrite($legacy . '/settings/override/site.ini.append.php', $ini, 0640);
        $y = "parameters:\n";
        foreach ($params as $k => $v) {
            $y .= "    $k: " . ($v === '' ? 'null' : $v) . "\n";
        }
        \Xne\Fs::atomicWrite($proj . '/ezpublish/config/parameters.yml', $y);
        \Xne\Fs::atomicWrite($proj . '/ezpublish/config/ezpublish.yml', "doctrine:\n    dbal:\n        connections:\n            default:\n"
            . "                driver: %database_driver%\n                host: %database_host%\n                port: %database_port%\n"
            . "                user: %database_user%\n                password: %database_password%\n                dbname: %database_name%\n                charset: UTF8\n\n"
            . "ezpublish:\n    repositories:\n        default:\n            engine: legacy\n            connection: default\n"
            . "    siteaccess:\n        default_siteaccess: site\n        list:\n            - site\n            - admin\n        groups:\n            site_group:\n                - site\n                - admin\n"
            . "        match:\n            URIElement: 1\n\n    system:\n        site_group:\n            repository: default\n        site:\n            languages:\n                - eng-GB\n        admin:\n            languages:\n                - eng-GB\n");
        \Xne\Fs::atomicWrite($proj . '/ezpublish/EzPublishKernel.php', "<?php\nclass EzPublishKernel {}\n");
        \Xne\Fs::atomicWrite($proj . '/ezpublish/console', "#!/usr/bin/env php\n<?php\n");
        \Xne\Fs::atomicWrite($proj . '/web/index.php', "<?php\n");
        \Xne\Fs::atomicWrite($proj . '/src/Acme/DemoBundle/AcmeDemoBundle.php', "<?php\nnamespace Acme\\DemoBundle;\nclass AcmeDemoBundle {}\n");
        \Xne\Fs::atomicWrite($proj . '/composer.json', json_encode(['name' => 'ezsystems/ezpublish-community', 'require' => ['php' => '>=5.4.4',
            'ezsystems/ezpublish-kernel' => '~5.4', 'ezsystems/ezpublish-legacy' => '~2014.11', 'acme/thing' => '~1.0'],
            'extra' => ['symfony-app-dir' => 'ezpublish', 'symfony-web-dir' => 'web', 'ezpublish-legacy-dir' => 'ezpublish_legacy']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $proj;
    }

    /** Every file of a tree with its checksum (a rollback must give it back exactly). @return array<string,string> */
    public static function tree(string $root): array
    {
        return \Xne\Client\Migrate::listing($root);
    }
}
