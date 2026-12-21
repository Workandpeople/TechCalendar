import React from 'react';
import { StyleSheet, Text } from 'react-native';
import type { PlanningAppointmentDocument } from '../types/api';
import colors from '../theme/colors';

const badges = {
  satisfactory: { label: 'Satisfaisant', icon: '\u263a\ufe0e', color: '#17623D', backgroundColor: colors.greenSoft },
  unsatisfactory: { label: 'Non satisfaisant', icon: '\u2639\ufe0e', color: '#A01736', backgroundColor: colors.coralSoft },
  unverifiable: { label: 'Inaccessible / non vérifiable', icon: '-', color: colors.ink, backgroundColor: colors.inkSoft },
};

export function ReportOutcome({ outcome }: Pick<PlanningAppointmentDocument, 'outcome'>) {
  if (!outcome || !Object.prototype.hasOwnProperty.call(badges, outcome)) {
    return null;
  }
  const { label, icon, ...tone } = badges[outcome];

  return (
    <Text accessibilityLabel={label} style={[styles.badge, tone]}>
      {icon} {label}
    </Text>
  );
}

const styles = StyleSheet.create({
  badge: {
    alignSelf: 'flex-start',
    marginTop: 4,
    paddingHorizontal: 6,
    paddingVertical: 2,
    borderRadius: 6,
    overflow: 'hidden',
    fontSize: 13,
    fontWeight: '600',
  },
});
