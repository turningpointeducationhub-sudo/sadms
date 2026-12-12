' Starts the SADMS Tally Agent without a window (used by the Windows start-up shortcut).
' Node.js: the copy in this folder's "node" subfolder (the complete package has it), else one installed on this PC.
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
folder = fso.GetParentFolderName(WScript.ScriptFullName)
shell.CurrentDirectory = folder
nodeExe = fso.BuildPath(folder, "node\node.exe")
If fso.FileExists(nodeExe) Then
  shell.Run """" & nodeExe & """ agent.mjs", 0, False
Else
  shell.Run "node agent.mjs", 0, False
End If
