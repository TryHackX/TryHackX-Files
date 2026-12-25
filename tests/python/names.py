from importlib import import_module
from pathlib import Path

import upload_server

PARTS = (upload_server, *(
    import_module(f"sidecar.{file.stem}") for file in sorted(Path(upload_server.__file__).parent.glob("sidecar/[a-z]*.py"))
))


def owners(name):
    return [part for part in PARTS if name in vars(part) and not any(vars(part)[name] is other for other in PARTS)]


class Names:
    __slots__ = ()

    def __getattr__(self, name):
        for part in owners(name):
            return vars(part)[name]
        raise AttributeError(name)

    def __setattr__(self, name, value):
        for part in owners(name) or PARTS:
            setattr(part, name, value)

    def __delattr__(self, name):
        for part in owners(name):
            delattr(part, name)


us = Names()
