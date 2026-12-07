// Servereinstellungen eines Postfachs
export interface Server { imapHost: string; imapPort: number; imapSecurity: string; smtpHost: string; smtpPort: number; smtpSecurity: string; login: string }
export interface Provider { name: string; appPassword: boolean; refused?: boolean; imap: [string, number, string]; smtp: [string, number, string] }
export const emptyServer = (): Server => ({ imapHost: '', imapPort: 993, imapSecurity: 'ssl', smtpHost: '', smtpPort: 465, smtpSecurity: 'ssl', login: '' })
