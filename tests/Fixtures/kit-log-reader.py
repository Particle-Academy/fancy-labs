"""Hold one private test log without delete sharing; standard library only."""
import ctypes
from ctypes import wintypes
from pathlib import Path
import sys
import time

root = Path(sys.argv[1]).resolve(strict=True)
anchor = Path(__file__).resolve().parents[2] / 'storage/framework/testing'
target, wait_ms = sys.argv[2], int(sys.argv[3])
assert root.is_relative_to(anchor.resolve(strict=True))
assert root.name.startswith('kit-log-sharing-') and target in ['log', 'meta'] and wait_ms > 0
path = root / ('held.log' if target == 'log' else 'held.log.meta.json')
assert path.is_file() and not path.is_symlink() and path.resolve().is_relative_to(root)
kernel = ctypes.WinDLL('kernel32', use_last_error=True)
kernel.CreateFileW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD, wintypes.LPVOID, wintypes.DWORD, wintypes.DWORD, wintypes.HANDLE]
kernel.CreateFileW.restype = wintypes.HANDLE
kernel.CloseHandle.argtypes = [wintypes.HANDLE]
kernel.CloseHandle.restype = wintypes.BOOL
handle = kernel.CreateFileW(str(path), 0x80000000, 0x1 | 0x2, None, 3, 0, None)
assert handle not in [None, ctypes.c_void_p(-1).value], ctypes.get_last_error()
try:
    (root / 'reader-ready').write_text('ready', encoding='utf-8')
    deadline = time.monotonic() + wait_ms / 1000
    while not (root / 'reader-release').is_file():
        assert time.monotonic() < deadline, 'The private reader was not released.'
        time.sleep(.01)
finally:
    assert kernel.CloseHandle(handle)
