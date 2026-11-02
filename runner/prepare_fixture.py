"""Build a clean synthetic WordPress DB once; jobs copy it, never share it.

Runs only at image build time, before any candidate source is supplied.
No production data or credentials are accepted by this script.
"""
from pathlib import Path
import os
import shutil
import subprocess
import time

site = Path('/tmp/site')
database = Path('/tmp/db')
environment = {'PATH': '/usr/bin:/bin', 'HOME': '/tmp', 'LANG': 'C.UTF-8'}


def execute(args):
    return subprocess.run(args, env=environment, user=1000, group=1000,
                          extra_groups=[], capture_output=True, timeout=120, check=True)


shutil.copytree('/opt/wordpress', site)
database.mkdir(); os.chown(database, 1000, 1000)
execute(['/usr/bin/mariadb-install-db', '--datadir=/tmp/db',
         '--auth-root-authentication-method=normal', '--skip-test-db'])
db = subprocess.Popen(['/usr/sbin/mariadbd', '--datadir=/tmp/db',
    '--socket=/tmp/db/mysql.sock', '--pid-file=/tmp/db/mysql.pid',
    '--skip-networking', '--skip-log-bin', '--innodb-buffer-pool-size=32M'],
    env=environment, user=1000, group=1000, extra_groups=[],
    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(300):
        if (database / 'mysql.sock').exists(): break
        if db.poll() is not None: raise RuntimeError('Synthetic fixture DB exited')
        time.sleep(.1)
    execute(['/usr/bin/mariadb', '--socket=/tmp/db/mysql.sock', '-u', 'root',
             '-e', 'CREATE DATABASE rehearsal CHARACTER SET utf8mb4;'])
    config = '<?php\n'
    for name, value in {'DB_NAME':'rehearsal', 'DB_USER':'root', 'DB_PASSWORD':'',
        'DB_HOST':'localhost:/tmp/db/mysql.sock', 'WP_HOME':'http://127.0.0.1:8080',
        'WP_SITEURL':'http://127.0.0.1:8080'}.items():
        config += 'define(' + repr(name) + ', ' + repr(value) + ');\n'
    config += "define('DISABLE_WP_CRON',true);define('WP_ENVIRONMENT_TYPE','local');define('WP_DEBUG',false);define('AUTOMATIC_UPDATER_DISABLED',true);$table_prefix='wp_';if(!defined('ABSPATH')){define('ABSPATH',__DIR__.'/');}require_once ABSPATH.'wp-settings.php';\n"
    (site / 'wp-config.php').write_text(config)
    mu = site / 'wp-content/mu-plugins'; mu.mkdir(exist_ok=True)
    (mu / 'isolated.php').write_text("<?php add_filter('pre_http_request',fn()=>new WP_Error('isolated','No outbound traffic'));add_filter('pre_wp_mail',fn()=>true);")
    script = Path('/tmp/install.php')
    script.write_text("<?php define('WP_INSTALLING',true);require '/tmp/site/wp-load.php';require ABSPATH.'wp-admin/includes/upgrade.php';wp_install('Synthetic preview','preview_owner','owner@example.invalid',false,'',bin2hex(random_bytes(32)));echo 'installed';")
    result = execute(['/usr/bin/php', str(script)])
    if result.stdout != b'installed': raise RuntimeError('Synthetic WordPress installation failed')
finally:
    db.terminate(); db.wait(timeout=30)
Path('/opt/moevibe').mkdir(exist_ok=True)
shutil.copy2(site / 'wp-config.php', '/opt/moevibe/wp-config.php')
shutil.move(str(database), '/opt/synthetic-db')
# Root in a job intentionally has no DAC_OVERRIDE. The immutable synthetic
# template must be readable without that capability; its fresh copy is chowned
# to the nonroot database user at runtime.
for directory, dirs, files in os.walk('/opt/synthetic-db'):
    os.chown(directory, 0, 0); os.chmod(directory, 0o755)
    for name in files:
        path = Path(directory) / name
        os.chown(path, 0, 0); os.chmod(path, 0o644)
shutil.rmtree(site)
script.unlink()
print('Built an inactive synthetic WordPress database; no candidate code included.')
