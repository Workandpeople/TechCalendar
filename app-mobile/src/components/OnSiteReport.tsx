import React, { useEffect, useState } from 'react';
import { ActivityIndicator, Alert, Image, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { capturePhoto as launchCamera } from '../media/camera';
import { apiFetch } from '../api/client';
import { MobileUploadFile } from '../api/planning';
import { AppointmentDetails, PlanningAppointment } from '../types/api';
import colors from '../theme/colors';

const reasons = [
  ['absent', 'Client absent'], ['refused', 'Refus du rendez-vous'], ['forgotten', 'Rendez-vous oublié'],
  ['unreachable', 'Client injoignable'], ['access', 'Accès impossible'], ['other', 'Autre'],
];

export function OnSiteReport({ appointment, details, onSent }: {
  appointment: PlanningAppointment; details: AppointmentDetails | null; onSent: () => void;
}): React.JSX.Element {
  const [open, setOpen] = useState(false);
  const [context, setContext] = useState<AppointmentDetails | null>(details);
  const [reason, setReason] = useState('absent');
  const [comment, setComment] = useState('');
  const [photo, setPhoto] = useState<MobileUploadFile | null>(null);
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState(false);
  const [requestId, setRequestId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const isMar = appointment.external_source === 'mymar';
  const basePath = appointment.report_path || (isMar ? `/mobile/mar/appointments/${Math.abs(appointment.id)}` : `/mobile/appointments/${appointment.id}`);

  useEffect(() => { if (!open) { setContext(details); } }, [details, open]);

  const begin = async () => {
    setError(null);
    try {
      const fresh = await apiFetch<AppointmentDetails & { request_id: string }>(`${basePath}/report-context`, { auth: true });
      if (!fresh.can_report) {
        throw new Error('Un signalement existe déjà ou ce rendez-vous ne peut plus être signalé.');
      }
      setContext(fresh);
      setRequestId(fresh.request_id);
      setOpen(true);
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : 'Vérification impossible.');
    }
  };

  const takePhoto = async () => {
    const result = await launchCamera({ mediaType: 'photo', quality: 0.8, maxWidth: 2048, maxHeight: 2048, saveToPhotos: false });
    const asset = result.assets?.[0];
    if (result.didCancel) { return; }
    if (!asset?.uri || result.errorCode) {
      Alert.alert('Photo impossible', result.errorMessage || 'Autorise la caméra dans les réglages du téléphone.');
      return;
    }
    setPhoto({ uri: asset.uri, name: asset.fileName || 'passage.jpg', type: asset.type || 'image/jpeg' });
  };

  const send = async (evidenceOnly = false) => {
    if (!context?.snapshot || !photo || !requestId) { return; }
    setSending(true);
    setError(null);
    const body = new FormData();
    body.append('request_id', requestId);
    body.append('snapshot', context.snapshot);
    body.append('reason', reason);
    body.append('comment', comment.trim());
    body.append('photo', photo as unknown as Blob);
    if (!isMar && context.report_context && context.context_signature) {
      body.append('report_context', context.report_context);
      body.append('context_signature', context.context_signature);
      if (evidenceOnly) { body.append('evidence_only', '1'); }
    }
    try {
      const response = await apiFetch<{ message: string }>(`${basePath}/report`, { method: 'POST', auth: true, body });
      setSent(true);
      setPhoto(null);
      setComment('');
      Alert.alert('Signalement enregistré', response.message);
      onSent();
    } catch (exception) {
      const message = exception instanceof Error ? exception.message : 'Envoi impossible. Réessaie.';
      setError(message);
      // Keep the original signed visit context and the photo when planning changes the new appointment.
      if (!isMar && !evidenceOnly && context.report_context && /recharge|changé|modifié|replanifi|réattribu/i.test(message)) {
        Alert.alert('Rendez-vous modifié', 'Conserver uniquement la preuve de cet ancien passage, sans modifier le nouveau rendez-vous ?', [
          { text: 'Annuler', style: 'cancel' }, { text: 'Conserver la preuve', onPress: () => send(true) },
        ]);
      }
    } finally {
      setSending(false);
    }
  };

  if (sent) { return <Text style={styles.saved}>{appointment.external_source === 'demo'
    ? 'Démonstration terminée. Aucun signalement réel envoyé.'
    : 'Signalement enregistré. Le planning a été informé.'}</Text>; }
  return (
    <View style={styles.section}>
      <Pressable accessibilityRole="button" onPress={begin} disabled={sending || open} style={styles.trigger}>
        <Text style={styles.triggerText}>Signaler un problème sur place</Text>
      </Pressable>
      {error ? <Text accessibilityRole="alert" style={styles.error}>{error}</Text> : null}
      {open ? <View style={styles.form}>
        <Text style={styles.label}>Motif du signalement</Text>
        <View style={styles.reasons}>{reasons.map(([value, label]) => (
          <Pressable key={value} accessibilityRole="radio" accessibilityState={{ checked: reason === value }} disabled={sending}
            onPress={() => setReason(value)} style={[styles.reason, value === reason && styles.selected]}>
            <Text style={styles.reasonText}>{label}</Text>
          </Pressable>
        ))}</View>
        <TextInput accessibilityLabel="Commentaire du signalement" multiline editable={!sending} placeholder="Précisions pour le planning…"
          value={comment} onChangeText={setComment} maxLength={2000} style={styles.input} />
        {photo ? <Image source={{ uri: photo.uri }} style={styles.photo} accessibilityLabel="Photo du passage" /> : null}
        <Pressable accessibilityRole="button" disabled={sending} onPress={takePhoto} style={styles.trigger}>
          <Text style={styles.triggerText}>{photo ? 'Reprendre la photo' : 'Prendre la photo obligatoire'}</Text>
        </Pressable>
        <Text style={styles.hint}>Photo et commentaire conservés au dossier pour le client et l’équipe interne, pas pour les délégataires. Le statut reste inchangé.</Text>
        <Pressable accessibilityRole="button" disabled={sending || !photo || (reason === 'other' && !comment.trim())}
          onPress={() => Alert.alert('Confirmer le signalement', 'Envoyer cette photo et ce commentaire au dossier ?', [
            { text: 'Annuler', style: 'cancel' }, { text: 'Envoyer', onPress: () => send() },
          ])} style={[styles.submit, (!photo || sending) && styles.disabled]}>
          {sending ? <ActivityIndicator color={colors.white} /> : <Text style={styles.submitText}>Valider le signalement</Text>}
        </Pressable>
      </View> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { marginTop: 24 }, trigger: { borderWidth: 1, borderColor: colors.danger, borderRadius: 14, padding: 15 },
  triggerText: { color: colors.danger, fontWeight: '700', textAlign: 'center' }, form: { gap: 14, paddingTop: 18 },
  label: { fontSize: 16, fontWeight: '700', color: colors.ink }, reasons: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  reason: { padding: 12, borderRadius: 12, borderWidth: 1, borderColor: colors.border }, selected: { backgroundColor: colors.goldSoft, borderColor: colors.gold },
  reasonText: { color: colors.ink }, input: { minHeight: 100, padding: 14, borderWidth: 1, borderColor: colors.border, borderRadius: 14, textAlignVertical: 'top', color: colors.ink },
  photo: { width: '100%', height: 180, borderRadius: 14 }, hint: { color: colors.inkMuted, lineHeight: 20 },
  submit: { backgroundColor: colors.danger, padding: 17, borderRadius: 14 }, submitText: { color: colors.white, fontWeight: '700', textAlign: 'center' },
  disabled: { opacity: 0.5 }, error: { color: colors.danger, marginTop: 10 }, saved: { color: colors.ink, backgroundColor: colors.greenSoft, padding: 16, marginTop: 20 },
});
