"""check_module_names.py —— 抓"模块级用了但没定义的名字"。

为什么需要它（第三次同类事故）：
  `py_compile` 只查语法，不查名字是否存在。
  已经踩过三次：
    ① 插入 HD 代码把 capture_loop 函数头吞了 → NameError；
    ② 加 threading.Lock() 忘了 import threading → NameError；
    ③ 把 STREAM_SIZE 从本文件挪到 real_stream 后忘了 import → NameError。
  前两次靠真 import 能抓到，但 phone_server 一 import 就起服务、不能直接导。

本脚本做静态检查：收集模块级（以及函数内）所有被读取的全局名字，
减去 Python 内置名 + 已 import 的名字 + 本文件定义的类/函数/变量，
剩下的就是可疑的"未定义引用"。允许名单里放已知的运行时注入名。

用法：
    python hok-bot/check_module_names.py            # 检查全部常驻脚本
    python hok-bot/check_module_names.py phone_server.py
"""
from __future__ import annotations

import ast
import builtins
import os
import sys

try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass

HERE = os.path.dirname(os.path.abspath(__file__))
TARGETS = ["phone_server.py", "push_agent.py", "real_stream.py",
           "hok_ssh.py", "bridge.py", "bot_base.py"]

BUILTINS = set(dir(builtins)) | {
    "__name__", "__file__", "__doc__", "__package__", "__spec__",
    "__loader__", "__builtins__", "self", "cls",
}


def defined_names(tree: ast.Module) -> set[str]:
    out: set[str] = set()
    for node in tree.body:
        if isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef,
                             ast.ClassDef)):
            out.add(node.name)
        elif isinstance(node, ast.Assign):
            for t in node.targets:
                for n in ast.walk(t):
                    if isinstance(n, ast.Name):
                        out.add(n.id)
        elif isinstance(node, ast.AnnAssign) and isinstance(node.target, ast.Name):
            out.add(node.target.id)
        elif isinstance(node, (ast.Import, ast.ImportFrom)):
            for a in node.names:
                out.add(a.asname or a.name.split(".")[0])
        elif isinstance(node, ast.Global):
            out.update(node.names)
        elif isinstance(node, ast.Try):
            for sub in ast.walk(node):
                if isinstance(sub, ast.Assign):
                    for t in sub.targets:
                        for n in ast.walk(t):
                            if isinstance(n, ast.Name):
                                out.add(n.id)
                elif isinstance(sub, (ast.FunctionDef, ast.ClassDef)):
                    out.add(sub.name)
                elif isinstance(sub, (ast.Import, ast.ImportFrom)):
                    for a in sub.names:
                        out.add(a.asname or a.name.split(".")[0])
        elif isinstance(node, ast.If):
            # `if __name__ == "__main__":` 块里也会有 import / 赋值 / with
            for sub in ast.walk(node):
                if isinstance(sub, ast.Assign):
                    for t in sub.targets:
                        for n in ast.walk(t):
                            if isinstance(n, ast.Name):
                                out.add(n.id)
                elif isinstance(sub, (ast.Import, ast.ImportFrom)):
                    for a in sub.names:
                        out.add(a.asname or a.name.split(".")[0])
                elif isinstance(sub, ast.withitem) and sub.optional_vars:
                    for n in ast.walk(sub.optional_vars):
                        if isinstance(n, ast.Name):
                            out.add(n.id)
                elif isinstance(sub, ast.For):
                    for n in ast.walk(sub.target):
                        if isinstance(n, ast.Name):
                            out.add(n.id)
    return out


def local_names(fn: ast.AST) -> set[str]:
    """函数内的形参、局部赋值、global 声明。

    注意推导式（ListComp/SetComp/DictComp/GeneratorExp）的循环变量
    作用域是**推导式自身**，但这里把它也算进外层即可 ——
    宁可漏报也不要误报，误报会让人不信这个检查器。
    """
    out: set[str] = set()
    if isinstance(fn, (ast.FunctionDef, ast.AsyncFunctionDef)):
        a = fn.args
        for arg in (a.posonlyargs + a.args + a.kwonlyargs):
            out.add(arg.arg)
        if a.vararg:
            out.add(a.vararg.arg)
        if a.kwarg:
            out.add(a.kwarg.arg)
    for n in ast.walk(fn):
        if isinstance(n, ast.Global):
            out.update(n.names)
        elif isinstance(n, ast.Assign):
            for t in n.targets:
                for x in ast.walk(t):
                    if isinstance(x, ast.Name):
                        out.add(x.id)
        elif isinstance(n, ast.AnnAssign) and isinstance(n.target, ast.Name):
            out.add(n.target.id)
        elif isinstance(n, ast.AugAssign) and isinstance(n.target, ast.Name):
            out.add(n.target.id)
        elif isinstance(n, ast.For):
            for x in ast.walk(n.target):
                if isinstance(x, ast.Name):
                    out.add(x.id)
        elif isinstance(n, ast.withitem):
            if n.optional_vars is not None:
                for x in ast.walk(n.optional_vars):
                    if isinstance(x, ast.Name):
                        out.add(x.id)
        elif isinstance(n, ast.ExceptHandler) and n.name:
            out.add(n.name)
        elif isinstance(n, (ast.Import, ast.ImportFrom)):
            for a in n.names:
                out.add(a.asname or a.name.split(".")[0])
        elif isinstance(n, (ast.FunctionDef, ast.AsyncFunctionDef, ast.ClassDef)):
            out.add(n.name)
        elif isinstance(n, ast.Lambda):
            for arg in (n.args.posonlyargs + n.args.args + n.args.kwonlyargs):
                out.add(arg.arg)
        elif isinstance(n, (ast.ListComp, ast.SetComp, ast.DictComp,
                            ast.GeneratorExp)):
            # 推导式的 for 目标 + 赋值表达式
            for sub in ast.walk(n):
                if isinstance(sub, ast.Name) and isinstance(sub.ctx, ast.Store):
                    out.add(sub.id)
    return out


def check(path: str) -> list[str]:
    src = open(path, encoding="utf-8").read()
    tree = ast.parse(src)
    mod_def = defined_names(tree)
    problems = []

    def walk_scope(node, scope_locals):
        for child in ast.iter_child_nodes(node):
            if isinstance(child, (ast.FunctionDef, ast.AsyncFunctionDef)):
                inner = scope_locals | local_names(child)
                walk_scope(child, inner)
            elif isinstance(child, ast.Lambda):
                walk_scope(child, scope_locals | local_names(child))
            elif isinstance(child, ast.ClassDef):
                walk_scope(child, scope_locals | local_names(child))
            elif isinstance(child, ast.Name) and isinstance(child.ctx, ast.Load):
                nm = child.id
                if (nm in BUILTINS or nm in scope_locals or nm in mod_def):
                    continue
                problems.append(f"{os.path.basename(path)}:{child.lineno} "
                                f"未定义的名字 `{nm}`")
                walk_scope(child, scope_locals)
            else:
                walk_scope(child, scope_locals)

    walk_scope(tree, set())
    # 去重
    seen = set()
    uniq = []
    for p in problems:
        if p not in seen:
            seen.add(p)
            uniq.append(p)
    return uniq


def main() -> int:
    targets = sys.argv[1:] or TARGETS
    total = 0
    for t in targets:
        p = t if os.path.isabs(t) else os.path.join(HERE, t)
        if not os.path.isfile(p):
            print(f"[SKIP] {t}（不存在）")
            continue
        try:
            probs = check(p)
        except SyntaxError as e:
            print(f"[FAIL] {t}: 语法错误 {e}")
            total += 1
            continue
        if probs:
            total += len(probs)
            for x in probs:
                print("[FAIL] " + x)
        else:
            print(f"[OK  ] {t}")
    print(f"\n===== 未定义名字引用：{total} 处 =====")
    return 0 if total == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
