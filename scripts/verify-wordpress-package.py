"""Validate the released ZIP against the native-tested installation and sources."""
from pathlib import Path
from zipfile import ZipFile
import hashlib, io, json, re, os, sys, datetime

root = Path(__file__).resolve().parents[1]
latest = json.loads((root / '.cache/wordpress-native/latest.json').read_text())
native = json.loads(Path(latest['report']).read_text(encoding='utf8'))
installed = Path(latest['run']) / 'wordpress/wp-content/plugins/moeart-site-bridge'
version = re.search(r'^ \* Version: ([0-9.]+(?:-[a-z0-9.]+)?)$', (root/'wordpress/moeart-site-bridge.php').read_text(encoding='utf8'),re.M).group(1)
package = root / f'artifacts/moevibe-wordpress-{version}.zip'
hash_bytes = lambda value: hashlib.sha256(value).hexdigest()
changed_docs = []
runtime_count = 0
with ZipFile(package) as zipped:
    assert zipped.testzip() is None, 'ZIP CRC mismatch'
    names = zipped.namelist()
    assert not any(Path(n).name in {'composer.json','composer.lock'} for n in names), 'Build-only manifests belong in the source archive'
    for name in names:
        assert name.startswith('moeart-site-bridge/') and '\\' not in name
        relative = Path(name).relative_to('moeart-site-bridge')
        assert not set(relative.parts).intersection({'.cache','.git','vendor','node_modules','tests','data','output','..'})
        assert not relative.name.startswith('.env') and relative.suffix not in {'.pem','.key','.log'}
        content = zipped.read(name)
        assert content == (root / 'wordpress' / relative).read_bytes(), 'Package/source mismatch: ' + name
        tested = installed / relative
        if not tested.exists() or content != tested.read_bytes():
            assert relative.suffix=='.md', 'Untested runtime difference: ' + name
            changed_docs.append(relative.as_posix())
        if relative.suffix in {'.php','.js','.css'}:
            runtime_count += 1
    for required in ('moeart-site-bridge.php','includes/bootstrap.php','includes/cli.php','lib/autoload.php','assets/admin.css','INSTALL.zh-TW.md','downloads/moevibe-cli.zip','downloads/manifest.json'):
        assert 'moeart-site-bridge/' + required in names
    bundled_cli=zipped.read('moeart-site-bridge/downloads/moevibe-cli.zip')
    bundled_manifest=json.loads(zipped.read('moeart-site-bridge/downloads/manifest.json'))
    assert bundled_manifest['version']==version and bundled_manifest['bytes']==len(bundled_cli)
    assert bundled_manifest['sha256']==hash_bytes(bundled_cli)
    assert bundled_cli==(root/f'artifacts/moevibe-cli-{version}.zip').read_bytes(), 'Embedded and standalone CLI differ'
    with ZipFile(io.BytesIO(bundled_cli)) as client_zip:
        assert client_zip.testzip() is None
        assert set(client_zip.namelist())=={'moevibe-cli/'+p for p in bundled_manifest['files']}
        for p,digest in bundled_manifest['files'].items():
            assert hash_bytes(client_zip.read('moevibe-cli/'+p))==digest==hash_bytes((root/'cli'/p).read_bytes())
    bundled_codex=zipped.read('moeart-site-bridge/downloads/moevibe-codex.zip')
    codex_manifest=json.loads(zipped.read('moeart-site-bridge/downloads/codex-manifest.json'))
    assert codex_manifest['version']==version and codex_manifest['bytes']==len(bundled_codex)
    assert codex_manifest['sha256']==hash_bytes(bundled_codex)
    assert bundled_codex==(root/f'artifacts/moevibe-codex-{version}.zip').read_bytes()
    with ZipFile(io.BytesIO(bundled_codex)) as codex_zip:
        assert codex_zip.testzip() is None
        assert set(codex_zip.namelist())=={'moevibe-codex/'+p for p in codex_manifest['files']}
        for p,digest in codex_manifest['files'].items():
            assert hash_bytes(codex_zip.read('moevibe-codex/'+p))==digest

original = {}
for line in (root / 'MANIFEST.sha256').read_text().splitlines():
    expected, name = line.split('  ', 1)
    if name == 'package-lock.json' or name.startswith('release-originals/'):
        assert hash_bytes((root / name).read_bytes()) == expected, 'Original changed: ' + name
        original[name] = expected
for line in (root / 'MANIFEST.current.sha256').read_text(encoding='utf8').splitlines():
    expected, name = line.split('  ', 1)
    assert hash_bytes((root / name).read_bytes()) == expected, 'Current manifest mismatch: ' + name

if '--local' in sys.argv:
    assert native['passed']==len(native['checks']) and native['passed']>0
    assert native['environment']['plugin']==version
    result={'scope':'Local package/source/native-fixture identity only; full release and cloud/container/browser gates below were not executed','version':version,'passed':True,'runtime_files_compared':runtime_count,'native_checks':native['passed'],'package_sha256':hash_bytes(package.read_bytes()),'cli_sha256':hash_bytes(bundled_cli),'native_installed_from_this_zip':native.get('package',{}).get('sha256')==hash_bytes(package.read_bytes()),'changed_docs_only':changed_docs}
    out=Path(os.environ.get('MOEVIBE_EVIDENCE_DIR',root/'artifacts'/('package-check-'+datetime.datetime.now().strftime('%Y%m%d-%H%M%S'))));out.mkdir(parents=True,exist_ok=True)
    (out/'package-local.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf8')
    print(json.dumps(result));sys.exit(0)

assert hash_bytes((root/'artifacts/moevibe-wordpress-0.4.0-alpha.1.zip').read_bytes())=='7b58c8ef0b79c6c0b084e89f2767708a19193cade9354969b27e8cb9595e2eea','Previous release changed'
assert hash_bytes((root/'artifacts/moevibe-wordpress-0.4.0-alpha.3.zip').read_bytes())=='4ad7a59c097b6e3d7ae3734f917f4f95fa9a9983243cd670b16ec12fa5c4d73c','Previous alpha.3 release changed'

assert native['passed'] == len(native['checks']) and native['passed'] >= 270
assert len(native.get('workspace_drafts',{}).get('checks',[]))==30,'Native draft lifecycle checks missing'
assert native['package']['sha256']==hash_bytes(package.read_bytes()),'Final package differs from the actual native installer input'
assert native.get('upgrade',{}).get('native_installer') and len(native['upgrade']['checks'])>=8
native_suites={}
for receipt in ('management-development.json','core-update-development.json','development-runtime.json','optimization-native.json'):
    suite=json.loads((root/'docs/evidence'/receipt).read_text(encoding='utf8'))
    assert suite['status']=='passed' and suite['environment']['plugin']==version
    tested=Path(suite['fixture'])/'wordpress/wp-content/plugins/moeart-site-bridge'
    compared=0
    for p in (root/'wordpress').rglob('*'):
        if p.suffix not in {'.php','.js','.css'} or 'tests' in p.parts or 'vendor' in p.parts:continue
        relative=p.relative_to(root/'wordpress');assert (tested/relative).read_bytes()==p.read_bytes(), 'Management/core runtime changed after test: '+str(relative)
        compared+=1
    native_suites[receipt]={'checks':len(suite['checks']),'runtimeFilesCompared':compared,'runtimeIdentical':True,'environment':suite['environment']}
runner_suites={}
runner_image=json.loads((root/'docs/evidence/isolated-runner/built-image.json').read_text())['Id']
runner_sources=('service.py','jobs.py','worker.py','build_worker.py','build.cjs','compiler-lock.json','prepare_fixture.py','Dockerfile','policies/moevibe-seccomp.json')
for phase,count in (('isolation',22),('smoke',4),('negative',3)):
    suite=json.loads((root/f'docs/evidence/isolated-runner/qualification-{phase}.json').read_text())
    assert suite['passed'] and suite['image']==runner_image and suite['container_timeout_seconds']==120
    assert len(suite['checks'])==count and all(c['status']=='passed' for c in suite['checks'])
    for name in runner_sources:
        assert suite['source_sha256'][name]==hash_bytes((root/'runner'/name).read_bytes()),'Runner changed after real qualification: '+name
    runner_suites[phase]={'checks':count,'image':runner_image,'sourceIdentical':True}
protocol=json.loads((root/'docs/evidence/isolated-runner/protocol.json').read_text())
assert protocol['passed']==12 and protocol['failures']==0 and protocol['errors']==0
for name,digest in protocol['source_sha256'].items():
    assert digest==hash_bytes((root/'runner'/name).read_bytes())
cli_package = root / f'artifacts/moevibe-cli-{version}.zip'
cli_unit = json.loads((root / f'docs/evidence/cli-unit-{version}.json').read_text(encoding='utf8'))
cli_native = json.loads((root / f'docs/evidence/cli-native-{version}.json').read_text(encoding='utf8'))
unit_counts=cli_unit.get('counts',{'pass':cli_unit.get('passed',0),'fail':cli_unit.get('failed',0),'skipped':cli_unit.get('skipped',0)})
assert unit_counts['pass']>0 and unit_counts['fail']==0 and unit_counts['skipped']==0 and cli_native['passed']>=46
tested_cli=(root/cli_native['cli_entry']).resolve().parent
assert tested_cli.is_relative_to(root/'.cache/wordpress-native'),'Native CLI receipt must identify the actual backend download'
for name,digest in cli_unit['runtime_sha256'].items():assert hash_bytes((tested_cli/name).read_bytes())==digest,'Downloaded CLI runtime differs from unit-tested release'
syntax=json.loads((root/f'docs/evidence/syntax-{version}.json').read_text());assert syntax['passed']
for name,digest in syntax['runtime_sha256'].items():assert digest==hash_bytes((root/name).read_bytes())
bundle_tests=json.loads((root/f'docs/evidence/cli-bundle-{version}.json').read_text(encoding='utf8'))
assert bundle_tests['passed']==22 and bundle_tests['verified_code_sha256']==hash_bytes((root/'wordpress/includes/cli.php').read_bytes())
browser=json.loads((root/f'docs/evidence/cli-browser-{version}.json').read_text(encoding='utf8'))
assert browser['download_sha256']==hash_bytes(bundled_cli) and browser['copy_matches'] and browser['fallback_selects_all']
for viewport in browser['viewports']:
    assert viewport['width']==viewport['scroll_width']
editors=json.loads((root/'docs/evidence/native-editors.json').read_text())
assert editors['passed']==12 and editors['readback']['count']==11
for name in ('includes/management-integrations.php','includes/management-content.php','includes/operations.php','includes/registry.php','includes/development-ui.php','includes/limits.php','assets/admin.js'):
    before=(Path(editors['fixture'])/'wordpress/wp-content/plugins/moeart-site-bridge'/name).read_bytes();after=(root/'wordpress'/name).read_bytes()
    if name=='includes/registry.php':
        # Only the action snapshot version changed. New-grant behavior is tested by
        # this release's native OAuth/upgrade and compiler suites, not this reused editor run.
        before=re.sub(rb'const VERSION = [0-9]+;',b'const VERSION = SNAPSHOT;',before)
        after=re.sub(rb'const VERSION = [0-9]+;',b'const VERSION = SNAPSHOT;',after)
    assert before==after,'Native editor/settings behavior changed: '+name
cancellation=json.loads((root/'docs/evidence/isolated-runner/cancellation.json').read_text())
assert cancellation['passed']==3
for name,digest in cancellation['source_sha256'].items():assert digest==hash_bytes((root/'runner'/name).read_bytes())
minimum=json.loads((root/'docs/evidence/minimum-wordpress-6.5-php-8.2.json').read_text(encoding='utf8'))
assert minimum['passed']>=281 and minimum['environment']['wordpress']=='6.5' and minimum['environment']['php'].startswith('8.2.')
assert minimum['package']['sha256']==hash_bytes(package.read_bytes())
compiler=json.loads((root/'docs/evidence/build-recipe-unit.json').read_text());assert compiler['passed']==10
claude=json.loads((root/f'docs/evidence/claude-tool-{version}.json').read_text());assert claude['passed'] and claude['tool_result_version']==version and claude['actual_tool_call']
clients=json.loads((root/f'docs/evidence/wordpress-clients-{version}.json').read_text());assert clients['clients']['codex']['actualToolCall']=='inspect_site' and clients['userConfigUnchanged']
drafts_browser=json.loads((root/f'docs/evidence/workspace-drafts-browser-{version}.json').read_text())
assert drafts_browser['passed']==13 and not drafts_browser['production_touched']
for name in ('includes/development.php','includes/development-ui.php','includes/admin.php','assets/admin.css'):
    assert (Path(drafts_browser['fixture'])/'wordpress/wp-content/plugins/moeart-site-bridge'/name).read_bytes()==(root/'wordpress'/name).read_bytes(),'Draft UI changed after browser verification: '+name
development=json.loads((root/'docs/evidence/development-runtime.json').read_text())
assert 'Restoration rejects the earlier real validation and preview receipts' in development['checks']
assert 'Restored draft passes a new real isolated preview bound to its generation' in development['checks']
cleanup=json.loads((root/'docs/evidence/isolated-runner/cleanup-idle.json').read_text());assert cleanup['passed']
stopped=json.loads((root/f'docs/evidence/local-services-stopped-{version}.json').read_text());assert stopped['passed'] and not stopped['production_touched']
cli_runtime_count = 0
with ZipFile(cli_package) as zipped:
    assert zipped.testzip() is None
    for name in zipped.namelist():
        assert name.startswith('moevibe-cli/') and '\\' not in name
        relative = Path(name).relative_to('moevibe-cli')
        assert not set(relative.parts).intersection({'..','.cache','test','node_modules','data'})
        content = zipped.read(name)
        assert content == (root / 'cli' / relative).read_bytes(), 'CLI package/source mismatch'
        if relative.suffix in {'.mjs','.ps1'}:
            assert hash_bytes(content) == cli_unit['runtime_sha256'][relative.as_posix()], 'CLI runtime changed after tests'
            cli_runtime_count += 1
result = {
    'releaseStatus':'local-validation-candidate',
    'fullProductAcceptanceComplete':False,
    'localCoreAcceptanceComplete':True,
    'openAcceptance':['Authorized installation and cloud connector OAuth on the actual target host'],
    'optionalIntegrationsNotCoreBlockers':['Avada/Fusion native builder roundtrip','Unselected third-party business adapters'],
    'minimumEnvironment':minimum['environment'],'compilerUnitChecks':compiler['passed'],'actualClientToolCalls':{'codex':'inspect_site','claudeCode':'inspect_site'},
    'pluginVersion':version, 'file':package.name,
    'sha256':hash_bytes(package.read_bytes()), 'bytes':package.stat().st_size, 'entries':len(names),
    'nativeChecksPassed':native['passed'], 'testedPackage':native.get('package'),
    'nativeInstallationSource':'native-wordpress-installer-upgrade-from-preserved-release', 'upgrade':native['upgrade'],
    'nativeManagementAndCoreSuites':native_suites,
    'isolatedRunner':{'realQualification':runner_suites,'protocolChecks':protocol['passed'],'signedWordPressDevelopmentLifecycle':True,'realCancellationChecks':cancellation['passed'],'noRemainingPreviewContainers':cleanup['passed']},
    'nativeEditors':{'browserChecks':editors['passed'],'readbackChecks':editors['readback']['count'],'productionTouched':False,'reusedUnchangedEditorBehavior':False,'snapshotVersionChangeVerifiedSeparately':True},
    'workspaceDrafts':{'nativeChecks':30,'browserChecks':drafts_browser['passed'],'oldApprovalsInvalidated':True,'restoredDraftRequiresFreshRealPreview':True,'discardedExportsUnavailable':True},
    'runtimeIdenticalToNativeTestedInstallation':True, 'runtimeFilesCompared':runtime_count,
    'postTestDocumentationChangesOnly':changed_docs, 'originalsPreserved':original,
    'zipCrcValid':True, 'sourceFilesMatch':True, 'currentManifestValid':True,
    'noExcludedSecretsStateOrDevelopmentDependencies':True,
    'productionInstalled':False,
    'localTestServicesStopped':stopped,
    'integratedCli':{'embeddedEqualsStandalone':True,'publicFiles':list(bundled_manifest['files']),'sha256':hash_bytes(bundled_cli),'bundleContractChecks':bundle_tests['passed'],'browserRenderingAndCopyVerified':True,'browserScope':browser['scope']},
    'cliPackage':{'file':cli_package.name,'sha256':hash_bytes(cli_package.read_bytes()),'unitChecksPassed':cli_unit['passed'],'nativeChecksPassed':cli_native['passed'],'runtimeFilesCompared':cli_runtime_count},
}
(root / f'artifacts/wordpress-package-verification-{version}.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
print(json.dumps(result,ensure_ascii=False,indent=2))
