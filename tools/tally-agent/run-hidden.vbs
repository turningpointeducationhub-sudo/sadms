' Starts the SADMS Tally Agent without a window (used by the Windows start-up shortcut).
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
shell.CurrentDirectory = fso.GetParentFolderName(WScript.ScriptFullName)
shell.Run "node agent.mjs", 0, False
