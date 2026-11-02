import { readFile, lstat } from 'node:fs/promises';
import { isAbsolute } from 'node:path';
import { createHash } from 'node:crypto';
import { ClientError } from './vault.mjs';

const digest = bytes => createHash('sha256').update(bytes).digest('hex');
/** Upload only. Installation remains a separately reviewable, journaled site action. */
export async function uploadPluginPackage(client, { path, plugin, sha256, request_id }) {
  if (!isAbsolute(path) || !/\.zip$/i.test(path) || !/^[A-Za-z0-9._:-]{8,48}$/.test(request_id) || !/^[a-f0-9]{64}$/.test(sha256)) throw new ClientError('invalid_input', '請指定本機 ZIP 完整路徑、SHA-256 與 8–48 字元的固定 request_id。');
  const info = await lstat(path);
  if (!info.isFile() || info.isSymbolicLink() || info.size < 1 || info.size > 16777216) throw new ClientError('invalid_input', '更新包須為一般 ZIP 檔且不超過 16 MiB。');
  const bytes = await readFile(path);
  if (bytes.length !== info.size || digest(bytes) !== sha256) throw new ClientError('invalid_input', '本機更新包已改變或 SHA-256 不符，尚未傳送。');
  const invoke = (name, args, step) => client.call(name, { ...args, request_id: `${request_id}:${step}` });
  const began = await invoke('begin_plugin_package_upload', { plugin, bytes: bytes.length, sha256 }, 'begin');
  if (began.status !== 'succeeded') return { phase: 'begin', ...began };
  const upload = began.result;
  if (typeof upload?.upload_id !== 'string' || !Number.isInteger(upload.chunk_bytes) || upload.chunk_bytes < 1 || upload.chunk_bytes > 98304) throw new ClientError('invalid_response', '網站上傳資訊格式錯誤。');
  // Stable chunk identities also make resuming a lost response safe: the client
  // journal queries each existing operation instead of sending the bytes again.
  for (let offset = 0; offset < bytes.length; offset += upload.chunk_bytes) {
    const part = bytes.subarray(offset, offset + upload.chunk_bytes);
    const receipt = await invoke('append_plugin_package_upload', { upload_id: upload.upload_id, offset, data_base64: part.toString('base64'), sha256: digest(part) }, `chunk-${offset}`);
    if (receipt.status !== 'succeeded') return { phase: 'chunk', offset, ...receipt };
  }
  const finished = await invoke('finish_plugin_package_upload', { upload_id: upload.upload_id }, 'finish');
  return { phase: 'package', ...finished, installed: false };
}
